<?php

namespace Tests\Feature;

use App\Mail\StudioMessage;
use App\Models\DomainEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Studio;
use App\Models\StudioEvent;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Services\Orders;
use App\Services\TicketSales;
use App\Support\TicketException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Decisions 56 and 57: event tickets, bought online with or without an account, sold at the door (also by phone), checked in by code. */
class TicketsTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];

    /** @var list<array<string, mixed>> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->fakeStripe(['api.stripe.com/*' => function (Request $request) {
            $path = Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/v1/');

            return match (true) {
                $path === 'customers' => Http::response(['id' => 'cus_'.Str::random(8)]),
                $path === 'checkout/sessions' => $this->createSession($request),
                str_ends_with($path, '/expire') => $this->expireSession(Str::between($path, 'checkout/sessions/', '/expire')),
                isset($this->sessions[Str::after($path, 'checkout/sessions/')]) => Http::response($this->sessions[Str::after($path, 'checkout/sessions/')]),
                default => Http::response(['error' => ['message' => "No such object: {$path}"]], 404),
            };
        }]);
    }

    private function createSession(Request $request)
    {
        $id = 'cs_'.(count($this->created) + 1);
        $this->created[] = $request->data();
        $this->sessions[$id] = ['id' => $id, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'open', 'payment_status' => 'unpaid',
            'url' => "https://checkout.stripe.com/c/pay/{$id}", 'expires_at' => (int) $request['expires_at'], 'metadata' => $request['metadata'], 'payment_intent' => null];

        return Http::response($this->sessions[$id]);
    }

    private function expireSession(string $id)
    {
        if ($this->sessions[$id]['status'] !== 'open') {
            return Http::response(['error' => ['message' => 'Only Checkout Sessions with a status in ["open"] can be expired.']], 400);
        }
        $this->sessions[$id]['status'] = 'expired';

        return Http::response($this->sessions[$id]);
    }

    private function pay(string $id): void
    {
        $order = Order::findOrFail($this->sessions[$id]['metadata']['loft_order_id']);
        $this->sessions[$id] = ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => "pi_{$id}",
            'amount_subtotal' => $order->subtotal_cents, 'amount_total' => $order->total_cents, 'currency' => 'usd', 'total_details' => ['amount_discount' => 0, 'amount_tax' => 0]] + $this->sessions[$id];
    }

    private function webhook(string $type, string $id, string $eventId): TestResponse
    {
        return $this->postWebhook(['id' => $eventId, 'type' => $type, 'account' => 'acct_A', 'data' => ['object' => ['id' => $id, 'object' => 'checkout.session']]]);
    }

    private function sales(): TicketSales
    {
        return app(TicketSales::class);
    }

    /** A studio taking payments, and a show a week out: $20 adult tickets, free kids' tickets, 50 seats. */
    private function makeEvent(array $attributes = [], ?Studio $studio = null): StudioEvent
    {
        $studio ??= $this->studio(['name' => 'Skyline', 'stripe_account_id' => 'acct_A', 'stripe_charges_enabled' => true]);
        $event = StudioEvent::create($attributes + [
            'studio_id' => $studio->id,
            'name' => 'Nutcracker in the Air',
            'starts_at' => now()->addDays(7)->setTime(23, 0),
            'venue' => 'Skyline Studio',
            'capacity' => 50,
            'published' => true,
        ]);
        $event->ticketTypes()->create(['studio_id' => $studio->id, 'name' => 'Adult', 'price_cents' => 2000, 'position' => 0]);
        $event->ticketTypes()->create(['studio_id' => $studio->id, 'name' => 'Kid 10 & under', 'description' => 'Bring two cans of food', 'price_cents' => 0, 'position' => 1]);

        return $event->load('ticketTypes');
    }

    /** @return array{0: int, 1: int} the adult and kid ticket type IDs */
    private function types(StudioEvent $event): array
    {
        return [$event->ticketTypes[0]->id, $event->ticketTypes[1]->id];
    }

    private function buy(StudioEvent $event, array $counts, string $email = 'ana@example.com', string $name = 'Ana Ruiz'): array
    {
        return $this->sales()->checkout($event, $counts, $name, $email, null, 'https://loft.test/t/__TOKEN__?session_id={CHECKOUT_SESSION_ID}', 'https://loft.test/back?cancelled=__TOKEN__');
    }

    public function test_buying_without_an_account_holds_the_tickets_and_paying_issues_them_with_one_email(): void
    {
        $event = $this->makeEvent();
        [$adult, $kid] = $this->types($event);

        ['purchase' => $purchase, 'url' => $url] = $this->buy($event, [$adult => 2, $kid => 1]);
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_1', $url);
        $this->assertSame(['pending', 'web', 3, 4000, null], [$purchase->status, $purchase->source, $purchase->quantity, $purchase->total_cents, $purchase->user_id]);
        $this->assertSame(40, strlen($purchase->token));
        $this->assertSame(3, Ticket::count());
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{8}$/', Ticket::first()->code);
        $this->assertSame(47, $this->sales()->availability($event)['left']); // held while paying

        // A guest: Stripe gets their email, not a Customer; free tickets stay off the payment page.
        $this->assertSame(['ana@example.com', false, 'tickets', false], [$this->created[0]['customer_email'], isset($this->created[0]['customer']),
            $this->created[0]['metadata']['loft_kind'], isset($this->created[0]['metadata']['loft_user_id'])]);
        $this->assertCount(1, $this->created[0]['line_items']);
        $this->assertSame(['Nutcracker in the Air · Adult', 2, 2000], [$this->created[0]['line_items'][0]['price_data']['product_data']['name'],
            (int) $this->created[0]['line_items'][0]['quantity'], (int) $this->created[0]['line_items'][0]['price_data']['unit_amount']]);
        $this->assertSame("https://loft.test/t/{$purchase->token}?session_id={CHECKOUT_SESSION_ID}", $this->created[0]['success_url']);
        Mail::assertNothingQueued();

        $this->pay('cs_1');
        $this->webhook('checkout.session.completed', 'cs_1', 'evt_1')->assertOk();
        $this->webhook('checkout.session.completed', 'cs_1', 'evt_1_retry')->assertOk(); // once only

        $order = Order::sole();
        $this->assertSame(['paid', 4000, null, ['tickets']], [$order->status, $order->total_cents, $order->user_id, $order->items->pluck('kind')->unique()->values()->all()]);
        $this->assertSame([2, 1], $order->items->pluck('quantity')->all());
        $this->assertSame('active', $purchase->fresh()->status);
        $this->assertSame(47, $this->sales()->availability($event)['left']);
        Mail::assertQueued(StudioMessage::class, 1);
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'tickets' && $m->hasTo('ana@example.com')
            && $m->headline === 'Your tickets to Nutcracker in the Air' && $m->details['Tickets'] === '2 × Adult, 1 × Kid 10 & under'
            && $m->details['Paid'] === '$40.00' && substr_count($m->details['Door codes'], '-') === 3 && $m->actionUrl === $purchase->url());
        $this->assertSame('Got 3 tickets to Nutcracker in the Air', DomainEvent::where('type', 'tickets.bought')->sole()->label());
    }

    public function test_a_checkout_that_expires_lets_the_tickets_go(): void
    {
        $event = $this->makeEvent(['capacity' => 2]);
        [$adult] = $this->types($event);

        ['purchase' => $first] = $this->buy($event, [$adult => 2]);
        $this->assertSame([0, false, 'Sold out.'], [$this->sales()->availability($event)['left'], $this->sales()->availability($event)['open'], $this->sales()->availability($event)['closed']]);
        try {
            $this->buy($event, [$adult => 1], 'ben@example.com');
            $this->fail('The held tickets should keep the event sold out.');
        } catch (TicketException $e) {
            $this->assertSame('Sold out.', $e->getMessage());
        }

        $this->expireSession('cs_1');
        $this->webhook('checkout.session.expired', 'cs_1', 'evt_2')->assertOk();
        $this->assertSame(['released', 'expired'], [$first->fresh()->status, Order::sole()->status]);
        $this->assertSame(2, $this->sales()->availability($event)['left']);
        $this->assertNotNull($this->buy($event, [$adult => 2], 'ben@example.com')['url']);
    }

    public function test_free_tickets_are_issued_at_once_and_limits_are_kept(): void
    {
        $event = $this->makeEvent(['max_per_order' => 4]);
        [$adult, $kid] = $this->types($event);
        $event->ticketTypes[1]->update(['capacity' => 3]);

        ['purchase' => $purchase, 'url' => $url] = $this->buy($event, [$kid => 2]);
        $this->assertNull($url);
        $this->assertSame([], $this->created); // no Stripe
        $this->assertSame(['active', 0, 0], [$purchase->status, $purchase->total_cents, Order::count()]);
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'tickets' && ! isset($m->details['Paid']));

        $refused = function (array $counts, string $message) use ($event) {
            try {
                $this->buy($event->fresh('ticketTypes'), $counts, 'ben@example.com');
                $this->fail("Expected: {$message}");
            } catch (TicketException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        };
        $refused([$kid => 2], 'Only 1 “Kid 10 & under” ticket is left.');
        $refused([$adult => 5], 'You can buy up to 4 tickets at a time.');
        $refused([$adult => 0, $kid => 0], 'Choose how many tickets you’d like.');
        $event->update(['sales_open' => false]);
        $refused([$adult => 1], 'Ticket sales are closed.');
        $event->update(['sales_open' => true]);
        $this->travelTo($event->starts_at->copy()->addMinutes(5));
        $refused([$adult => 1], 'Online ticket sales have closed. Ask the studio about tickets at the door.');
        $this->assertTrue($this->sales()->availability($event, atDoor: true)['open']); // staff still sell at the door
        $this->travelTo($event->starts_at->copy()->addHours(4));
        $refused([$adult => 1], 'This event has ended.');
    }

    public function test_staff_sell_at_the_door_check_people_in_and_undoing_a_sale_cancels_its_tickets(): void
    {
        $event = $this->makeEvent();
        [$adult, $kid] = $this->types($event);
        $owner = $this->userIn($event->studio, 'owner');

        $purchase = $this->sales()->sellAtDoor($event, [$adult => 2, $kid => 1], $owner, 'cash', null, 'Cam Lee', 'cam@example.com', 'Paid at the door');
        $this->assertSame(['active', 'staff', 4000, 'Cam Lee'], [$purchase->status, $purchase->source, $purchase->total_cents, $purchase->buyer_name]);
        $order = Order::sole();
        $this->assertSame(['in_person', 'cash', 4000, 'paid', true], [$order->channel, $order->method, $order->total_cents, $order->status, $order->walk_in]);
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'tickets' && $m->hasTo('cam@example.com'));

        // Check in by code, however it's typed; once only.
        $ticket = $purchase->tickets->first();
        $typed = strtolower(substr($ticket->code, 0, 4).' '.substr($ticket->code, 4));
        $found = $this->sales()->findByCode($event, $typed);
        $this->assertTrue($found->is($ticket));
        $this->assertTrue($this->sales()->checkIn($found, $owner));
        $this->assertFalse($this->sales()->checkIn($found->fresh(), $owner));
        $this->assertNull($this->sales()->findByCode($event, 'ZZZZ-ZZZZ'));

        // A walk-up comp, checked in at once, with no email.
        $comp = $this->sales()->sellAtDoor($event, [$kid => 1], $owner, 'comp', null, null, null, null, checkIn: true);
        $this->assertSame(['At the door', 0, 1], [$comp->buyer_name, $comp->total_cents, $comp->tickets()->whereNotNull('checked_in_at')->count()]);

        app(Orders::class)->void($order, $owner);
        $this->assertSame('cancelled', $purchase->fresh()->status);
        $this->assertSame(1, DomainEvent::where('type', 'tickets.cancelled')->count()); // one purchase, two order lines
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'tickets_cancelled' && $m->hasTo('cam@example.com'));
        $this->assertFalse($this->sales()->checkIn($purchase->tickets->last()->fresh(), $owner));
        $this->assertSame(49, $this->sales()->availability($event)['left']); // only the comp counts now
    }

    public function test_a_refund_from_stripe_cancels_the_tickets(): void
    {
        $event = $this->makeEvent();
        [$adult] = $this->types($event);
        ['purchase' => $purchase] = $this->buy($event, [$adult => 1]);
        $this->pay('cs_1');
        $this->webhook('checkout.session.completed', 'cs_1', 'evt_1')->assertOk();

        app(Orders::class)->refunded(Order::sole(), 2000);
        $this->assertSame('cancelled', $purchase->fresh()->status);
        $this->assertSame('Tickets to Nutcracker in the Air cancelled (refunded)', DomainEvent::where('type', 'tickets.cancelled')->sole()->label());
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'tickets_cancelled' && $m->after === ['Your payment was refunded.']);
    }

    public function test_the_hourly_sweep_settles_checkouts_the_webhook_missed(): void
    {
        $event = $this->makeEvent();
        [$adult] = $this->types($event);
        ['purchase' => $paid] = $this->buy($event, [$adult => 1]);
        ['purchase' => $abandoned] = $this->buy($event, [$adult => 1], 'ben@example.com');
        $this->pay('cs_1');

        $this->travel(TicketSales::HOLD_MINUTES + 11)->minutes();
        $this->assertSame(2, $this->sales()->sweep());
        $this->assertSame(['active', 'released'], [$paid->fresh()->status, $abandoned->fresh()->status]);
        $this->assertSame(0, $this->sales()->sweep());
    }

    public function test_anyone_buys_tickets_on_the_studio_site_and_sees_them_on_their_private_page(): void
    {
        $event = $this->makeEvent(['description' => "Our winter show.\nAbout an hour."]);
        [$adult, $kid] = $this->types($event);
        $slug = $event->studio->slug;

        $this->get("/{$slug}")->assertOk()->assertSee('Events');
        $this->get("/{$slug}/events")->assertOk()->assertSee('Nutcracker in the Air')->assertSee('Free – $20.00')->assertSee('Get tickets');
        $this->get("/{$slug}/events/{$event->id}")->assertOk()->assertSee('Our winter show.')->assertSee('Bring two cans of food')->assertSee('no account needed');

        $this->post("/{$slug}/events/{$event->id}", ['name' => '', 'email' => 'nope', 'qty' => [$adult => 1]])->assertSessionHasErrors(['name', 'email']);
        $this->post("/{$slug}/events/{$event->id}", ['name' => 'Ana Ruiz', 'email' => 'ana@example.com', 'qty' => [$adult => 2, $kid => 1]])
            ->assertRedirect('https://checkout.stripe.com/c/pay/cs_1');
        $purchase = TicketPurchase::sole();
        $this->assertStringContainsString("/{$slug}/tickets/{$purchase->token}?session_id=", $this->created[0]['success_url']);

        // Back from Stripe, paid: the page settles it at once.
        $this->pay('cs_1');
        $this->get("/{$slug}/tickets/{$purchase->token}?session_id=cs_1")->assertOk()
            ->assertSee('Show this page or your email at the door')->assertSee($purchase->tickets->first()->codeLabel())->assertSee('Kid 10 &amp; under', false);
        $this->assertSame('active', $purchase->fresh()->status);
        $this->get("/{$slug}/tickets/".Str::random(40))->assertNotFound();

        // Coming back without paying lets the tickets go.
        $this->post("/{$slug}/events/{$event->id}", ['name' => 'Ben Ode', 'email' => 'ben@example.com', 'qty' => [$adult => 1]])->assertRedirect('https://checkout.stripe.com/c/pay/cs_2');
        $second = TicketPurchase::latest('id')->first();
        $this->get("/{$slug}/events/{$event->id}?cancelled={$second->token}")->assertOk();
        $this->assertSame('released', $second->fresh()->status);
        $this->get("/{$slug}/tickets/{$second->token}")->assertOk()->assertSee('wasn’t completed');

        // Drafts aren't on the site.
        $event->update(['published' => false]);
        $this->get("/{$slug}/events")->assertOk()->assertDontSee('Nutcracker in the Air');
        $this->get("/{$slug}/events/{$event->id}")->assertNotFound();

        // Staff see the buyer's name on the sale, though they have no account.
        $this->actingAs($this->userIn($event->studio, 'owner'))->get("/{$slug}/admin/sales")->assertOk()->assertSee('Ana Ruiz')->assertDontSee('Account deleted');
    }

    public function test_staff_set_up_an_event_and_work_the_door(): void
    {
        $studio = $this->studio(['name' => 'Skyline', 'stripe_account_id' => 'acct_A', 'stripe_charges_enabled' => true]);
        $owner = $this->userIn($studio, 'owner');
        $this->actingAs($owner);
        $slug = $studio->slug;
        $date = now()->addDays(10)->format('Y-m-d');

        $this->get("/{$slug}/admin/events")->assertOk()->assertSee('No events yet');
        $this->get("/{$slug}/admin/events/create")->assertOk()->assertSee('General admission');
        $form = ['name' => 'Spring Showcase', 'date' => $date, 'start_time' => '18:00', 'end_time' => '20:00', 'venue' => 'Skyline Studio', 'capacity' => 80,
            'max_per_order' => 8, 'published' => 1, 'sales_open' => 1, 'types' => [['name' => 'Adult', 'price' => '15'], ['name' => 'Child', 'price' => '', 'capacity' => 20], ['name' => '', 'price' => '']]];
        $this->post("/{$slug}/admin/events", $form)->assertSessionHasErrors(['types.1.price' => 'Give this ticket a price (0 for free).']);
        $form['types'][1]['price'] = '5';
        $this->post("/{$slug}/admin/events", $form)->assertRedirect()->assertSessionHas('success', 'Event created and on your site.');

        $event = StudioEvent::sole();
        $this->assertSame([$studio->parseLocal("{$date} 18:00")->toIso8601String(), $studio->parseLocal("{$date} 20:00")->toIso8601String(), 80, 8, true],
            [$event->starts_at->toIso8601String(), $event->ends_at->toIso8601String(), $event->capacity, $event->max_per_order, $event->published]);
        $this->assertSame([['Adult', 1500, null], ['Child', 500, 20]], $event->ticketTypes->map(fn ($t) => [$t->name, $t->price_cents, $t->capacity])->all());
        [$adult, $child] = $event->ticketTypes;

        $this->get("/{$slug}/admin/events")->assertOk()->assertSee('Spring Showcase')->assertSee('On sale');
        $this->get("/{$slug}/admin/events/{$event->id}")->assertOk()->assertSee('No tickets yet')->assertSee('Sell at the door');
        $this->post("/{$slug}/admin/events/{$event->id}/sell", ['qty' => [$adult->id => 2], 'method' => 'cash', 'name' => 'Dee Park', 'check_in' => 0])
            ->assertRedirect()->assertSessionHas('success', '2 tickets added.');
        $ticket = Ticket::first();
        $this->get("/{$slug}/admin/events/{$event->id}")->assertOk()->assertSee('Dee Park')->assertSee($ticket->codeLabel())->assertSee('2 sold of 80')->assertSee('$30.00');
        $this->get("/{$slug}/admin/events/{$event->id}?q=dee")->assertOk()->assertSee('Dee Park');
        $this->get("/{$slug}/admin/events/{$event->id}?q=nobody")->assertOk()->assertSee('Nobody matches that.');

        // Before voiding the sale, staff are told it cancels the tickets: the prompt says what each sale's void undoes.
        $sale = Order::sole();
        $this->get("/{$slug}/admin/sales")->assertOk()->assertSee("Void order #{$sale->number}? Event tickets are cancelled. Use this for mistakes.");
        $mixed = (new Order)->setRelation('items', collect([new OrderItem(['entitlement_id' => 1]), new OrderItem(['product_variant_id' => 2])]));
        $this->assertSame('Plans it added are cancelled and products go back into stock.', $mixed->voidEffects());

        $this->post("/{$slug}/admin/events/{$event->id}/check-in", ['code' => strtolower($ticket->code)])->assertSessionHas('success', 'Checked in: Adult for Dee Park.');
        $this->post("/{$slug}/admin/events/{$event->id}/check-in", ['code' => $ticket->code])->assertSessionHas('warning');
        $this->post("/{$slug}/admin/events/{$event->id}/check-in", ['code' => 'NOPE'])->assertSessionHas('error', 'No ticket to this event has that code.');
        $this->post("/{$slug}/admin/events/{$event->id}/tickets/{$ticket->id}/undo")->assertSessionHas('success', 'Check-in undone.');
        $this->assertNull($ticket->fresh()->checked_in_at);

        // A ticket type people have bought can't be removed.
        $edit = $form;
        $edit['types'] = [['id' => $adult->id, 'name' => 'Adult', 'price' => '15', 'remove' => 1], ['id' => $child->id, 'name' => 'Child', 'price' => '6', 'capacity' => 20]];
        $this->put("/{$slug}/admin/events/{$event->id}", $edit)->assertSessionHasErrors(['types.0.remove']);
        $edit['types'][0]['remove'] = 0;
        $this->put("/{$slug}/admin/events/{$event->id}", $edit)->assertSessionHas('success', 'Saved.');
        $this->assertSame(600, $child->fresh()->price_cents);

        $purchase = TicketPurchase::sole();
        $this->post("/{$slug}/admin/events/{$event->id}/purchases/{$purchase->id}/cancel")->assertSessionHas('success', 'Dee Park’s tickets are cancelled. To give money back, refund the payment under Sales.');
        $this->assertSame('cancelled', $purchase->fresh()->status);

        // Another studio's event is out of reach, and so is the page for anyone but admins.
        $other = $this->makeEvent(studio: $this->studio());
        $this->get("/{$slug}/admin/events/{$other->id}")->assertNotFound();
        $member = $this->userIn($studio, 'instructor');
        $this->actingAs($member)->get("/{$slug}/admin/events")->assertForbidden();
    }

    public function test_someone_at_the_door_pays_on_their_own_phone_and_is_checked_in(): void
    {
        $event = $this->makeEvent();
        [$adult, $kid] = $this->types($event);
        $slug = $event->studio->slug;
        $owner = $this->userIn($event->studio, 'owner');
        $this->travelTo($event->starts_at->copy()->addMinutes(5)); // online sales have closed; the door hasn't
        $this->actingAs($owner);
        $admin = "/{$slug}/admin/events/{$event->id}";

        $this->get($admin)->assertOk()->assertSee('Card, on their phone (scan a code)');
        $response = $this->post("{$admin}/sell", ['qty' => [$adult => 2, $kid => 1], 'method' => 'phone', 'check_in' => 1]);
        $purchase = TicketPurchase::sole();
        $page = "{$admin}/purchases/{$purchase->id}/pay";
        $response->assertRedirect($page);
        $this->assertSame(['pending', 'staff', 4000, true], [$purchase->status, $purchase->source, $purchase->total_cents, $purchase->check_in_when_paid]);
        $order = Order::sole();
        $this->assertSame(['pending', 'in_person', 'phone', 4000, $owner->id, 'cs_1', null],
            [$order->status, $order->channel, $order->method, $order->total_cents, $order->recorded_by_user_id, $order->stripe_checkout_session_id, $order->number]);

        // Stripe takes cards only (nothing that clears days later), asks for their email, and sends them back to their tickets.
        $this->assertSame([['card'], false, $purchase->url().'?session_id={CHECKOUT_SESSION_ID}', $purchase->url()], [$this->created[0]['payment_method_types'],
            isset($this->created[0]['customer_email']), $this->created[0]['success_url'], $this->created[0]['cancel_url']]);
        $this->assertCount(1, $this->created[0]['line_items']); // the free ticket stays off the payment page

        // Staff see the code, waiting; the tickets are held and nobody's in yet.
        $this->get($page)->assertOk()->assertSee('Scan to pay')->assertSee('$40.00')->assertSee('2 × Adult, 1 × Kid 10 &amp; under', false)
            ->assertSee('class="pay-code"', false)->assertSee('http-equiv="refresh"', false)->assertSee('Cancel sale');
        $this->get($admin)->assertOk()->assertSee('Show code to pay')->assertSee('Paying');
        $this->assertSame(47, $this->sales()->availability($event, atDoor: true)['left']);
        $this->assertSame(0, Ticket::whereNotNull('checked_in_at')->count());
        $this->get("/{$slug}/admin/payments")->assertOk()->assertDontSee('Card, on their phone'); // not a sale until it's paid
        $this->get("/{$slug}/admin/sales")->assertOk()->assertDontSee('Card, on their phone');

        // The code leads straight to Stripe; coming back without paying, the tickets page has the way to pay.
        $this->get("/{$slug}/tickets/{$purchase->token}/pay")->assertRedirect('https://checkout.stripe.com/c/pay/cs_1');
        $this->get("/{$slug}/tickets/{$purchase->token}")->assertOk()->assertSee('Pay $40.00')->assertDontSee('Bank payments')->assertDontSee($purchase->tickets->first()->codeLabel());
        $this->get("/{$slug}/tickets/".Str::random(40).'/pay')->assertNotFound();
        Mail::assertNothingQueued();

        // Paid: staff's page notices, and everyone's in. Their name and email come from Stripe.
        $this->pay('cs_1');
        $this->sessions['cs_1']['customer_details'] = ['name' => 'Ana Ruiz', 'email' => 'ana@example.com'];
        $this->get($page)->assertRedirect($admin)->assertSessionHas('success', 'Paid by phone: $40.00 from Ana Ruiz for 3 tickets, checked in.');
        $purchase->refresh();
        $this->assertSame(['active', 'Ana Ruiz', 'ana@example.com'], [$purchase->status, $purchase->buyer_name, $purchase->buyer_email]);
        $this->assertSame(3, $purchase->tickets()->whereNotNull('checked_in_at')->where('checked_in_by_user_id', $owner->id)->count());
        $order->refresh();
        $this->assertSame(['paid', 'pi_cs_1', true, 'Card, on their phone'], [$order->status, $order->stripe_payment_intent_id, $order->canRefund(), $order->methodLabel()]);
        $this->assertNotNull($order->number);

        // Everything that hears later changes nothing.
        $this->webhook('checkout.session.completed', 'cs_1', 'evt_1')->assertOk();
        $this->get($page)->assertRedirect($admin);
        $this->get("/{$slug}/tickets/{$purchase->token}/pay")->assertRedirect($purchase->url());
        $this->get("/{$slug}/tickets/{$purchase->token}?session_id=cs_1")->assertOk()->assertSee('You’re checked in. Enjoy!');
        Mail::assertQueued(StudioMessage::class, 1);
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'tickets' && $m->hasTo('ana@example.com') && $m->details['Paid'] === '$40.00');
        $this->get("/{$slug}/admin/payments")->assertOk()->assertSee('Card, on their phone')->assertSee('Ana Ruiz');

        // A refund cancels the tickets, like any other sale paid through Stripe.
        $this->get("/{$slug}/admin/orders/{$order->id}/refund")->assertOk()->assertSee('goes back to the card');
        app(Orders::class)->refunded($order, 4000, $owner);
        $this->assertSame('cancelled', $purchase->fresh()->status);
        $this->get($page)->assertRedirect($admin)->assertSessionHas('warning', 'Those tickets have been cancelled.');
    }

    public function test_a_phone_sale_can_be_cancelled_unless_it_was_just_paid(): void
    {
        $event = $this->makeEvent(['capacity' => 2]);
        [$adult] = $this->types($event);
        $slug = $event->studio->slug;
        $owner = $this->userIn($event->studio, 'owner');
        $this->actingAs($owner);
        $admin = "/{$slug}/admin/events/{$event->id}";

        // At a price staff set, it's one line for the lot.
        $purchase = $this->sales()->sellByPhone($event, [$adult => 2], $owner, 3000, 'Cam Lee', null, 'Two for $30');
        $this->assertSame(['Nutcracker in the Air · 2 × Adult', 3000], [$this->created[0]['line_items'][0]['price_data']['product_data']['name'],
            (int) $this->created[0]['line_items'][0]['price_data']['unit_amount']]);
        $this->assertSame(0, $this->sales()->availability($event, atDoor: true)['left']);

        $this->post("{$admin}/purchases/{$purchase->id}/pay/cancel")->assertRedirect($admin)
            ->assertSessionHas('warning', 'That sale was closed without a payment. Nothing was charged, and the tickets were let go.');
        $this->assertSame(['released', 'expired', 'expired'], [$purchase->fresh()->status, Order::sole()->status, $this->sessions['cs_1']['status']]);
        $this->assertSame(2, $this->sales()->availability($event, atDoor: true)['left']);
        $this->get("/{$slug}/tickets/{$purchase->token}/pay")->assertRedirect($purchase->url()); // the old code no longer takes money
        $this->get("/{$slug}/admin/payments")->assertOk()->assertDontSee('Cam Lee');

        // Cancelled just as they paid: the sale stands. Not checked in, since staff didn't ask for it.
        $second = $this->sales()->sellByPhone($event, [$adult => 1], $owner, null, 'Dee Park', 'dee@example.com');
        $this->assertSame('dee@example.com', $this->created[1]['customer_email']);
        $this->pay('cs_2');
        $this->sessions['cs_2']['customer_details'] = ['name' => 'D PARK', 'email' => 'other@example.com'];
        $this->post("{$admin}/purchases/{$second->id}/pay/cancel")->assertRedirect($admin)->assertSessionHas('success', 'Paid by phone: $20.00 from Dee Park for 1 ticket.');
        $this->assertSame(['active', 'Dee Park', 'dee@example.com', null], [$second->fresh()->status, $second->fresh()->buyer_name, $second->fresh()->buyer_email, $second->tickets()->sole()->checked_in_at]);

        // Cash sales have no code to show, and instructors can't open one.
        $cash = $this->sales()->sellAtDoor($event, [$adult => 1], $owner, 'cash', null, null, null);
        $this->get("{$admin}/purchases/{$cash->id}/pay")->assertNotFound();
        $this->actingAs($this->userIn($event->studio, 'instructor'))->get("{$admin}/purchases/{$second->id}/pay")->assertForbidden();
    }

    public function test_phone_sales_settle_without_the_staff_page_open(): void
    {
        $event = $this->makeEvent();
        [$adult] = $this->types($event);
        $owner = $this->userIn($event->studio, 'owner');
        $sell = fn () => $this->sales()->sellByPhone($event, [$adult => 1], $owner, null, null, null, null, checkIn: true);
        [$webhook, $buyer, $sweptPaid, $walkedAway] = [$sell(), $sell(), $sell(), $sell()];

        $this->pay('cs_1');
        $this->webhook('checkout.session.completed', 'cs_1', 'evt_1')->assertOk();
        $this->pay('cs_2');
        $this->get("/{$event->studio->slug}/tickets/{$buyer->token}?session_id=cs_2")->assertOk()->assertSee('You’re checked in. Enjoy!');
        $this->pay('cs_3');
        $this->travel(TicketSales::HOLD_MINUTES + 11)->minutes();
        $this->assertSame(2, $this->sales()->sweep());

        foreach ([$webhook, $buyer, $sweptPaid] as $purchase) {
            $this->assertSame(['active', true, $owner->id], [$purchase->fresh()->status, $purchase->tickets()->sole()->isCheckedIn(), $purchase->tickets()->sole()->checked_in_by_user_id]);
        }
        $this->assertSame(['released', false], [$walkedAway->fresh()->status, $walkedAway->tickets()->sole()->isCheckedIn()]);
        $this->assertSame(0, $this->sales()->sweep());
        Mail::assertNothingQueued(); // nobody gave an email
    }

    public function test_paying_by_phone_needs_stripe_and_something_to_pay(): void
    {
        $event = $this->makeEvent();
        [$adult, $kid] = $this->types($event);
        $admin = "/{$event->studio->slug}/admin/events/{$event->id}";
        $this->actingAs($this->userIn($event->studio, 'owner'));

        $this->from($admin)->post("{$admin}/sell", ['qty' => [$kid => 2], 'method' => 'phone'])->assertRedirect($admin)
            ->assertSessionHas('error', 'Card payments must be at least $0.50. For free tickets, choose “No charge (comp)”.');
        $this->from($admin)->post("{$admin}/sell", ['qty' => [$adult => 51], 'method' => 'phone'])->assertSessionHas('error', 'Only 50 “Adult” tickets are left.');
        $this->assertSame([0, 0, []], [TicketPurchase::count(), Order::count(), $this->created]);

        $event->studio->update(['stripe_charges_enabled' => false]);
        $this->get($admin)->assertOk()->assertDontSee('on their phone');
        $this->post("{$admin}/sell", ['qty' => [$adult => 1], 'method' => 'phone'])->assertSessionHasErrors('method');

        $demo = $this->makeEvent(studio: $this->studio(['stripe_account_id' => 'acct_D', 'stripe_charges_enabled' => true, 'demo_expires_at' => now()->addDay()]));
        $this->actingAs($this->userIn($demo->studio, 'owner'))->get("/{$demo->studio->slug}/admin/events/{$demo->id}")->assertOk()->assertDontSee('on their phone');
    }

    public function test_a_demo_studio_never_says_it_emailed_anyone(): void
    {
        $studio = $this->studio(['name' => 'Skyline', 'demo_expires_at' => now()->addDay()]);
        $event = $this->makeEvent(studio: $studio);
        [$adult, $kid] = $this->types($event);
        $slug = $studio->slug;

        $this->post("/{$slug}/events/{$event->id}", ['name' => 'Ana Ruiz', 'email' => 'ana@example.com', 'qty' => [$kid => 1]])
            ->assertRedirect()->assertSessionHas('success', 'You’re all set! Demo studios don’t send email, so your tickets are only on this page.');

        $this->actingAs($this->userIn($studio, 'owner'));
        $this->post("/{$slug}/admin/events/{$event->id}/sell", ['qty' => [$adult => 1], 'method' => 'cash', 'name' => 'Dee Park', 'email' => 'dee@example.com', 'check_in' => 0])
            ->assertSessionHas('success', '1 ticket added.');
        $purchase = TicketPurchase::where('buyer_name', 'Dee Park')->sole();
        $this->post("/{$slug}/admin/events/{$event->id}/purchases/{$purchase->id}/cancel")
            ->assertSessionHas('success', 'Dee Park’s tickets are cancelled. To give money back, refund the payment under Sales.');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }
}
