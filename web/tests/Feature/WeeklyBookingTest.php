<?php

namespace Tests\Feature;

use App\Mail\StudioMessage;
use App\Models\Attendee;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\DomainEvent;
use App\Models\Entitlement;
use App\Models\Plan;
use App\Models\Program;
use App\Models\Studio;
use App\Models\User;
use App\Models\WeeklyBooking;
use App\Services\Bookings;
use App\Services\WeeklyBookings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Book every week (decision 54), carrying on an in-person month online (decision 53), and the weekly-limit wording. */
class WeeklyBookingTest extends TestCase
{
    /** @return array{0: Studio, 1: User, 2: Attendee, 3: Program, 4: list<ClassSession>} */
    private function weeklyClass(array $studio = []): array
    {
        $studio = $this->studio(['timezone' => 'UTC'] + $studio);
        $user = $this->userIn($studio, 'member', ['first_name' => 'Priya']);
        $maya = $this->attendee($studio, $user, ['first_name' => 'Maya']);
        $program = $this->program($studio, ['title' => 'Kids Silks', 'weekday' => 2, 'start_time' => '16:00']);
        $sessions = [];
        foreach ([1, 8, 15, 22, 29, 36] as $days) {
            $sessions[] = $this->classSession($program, ['starts_at' => now()->addDays($days)->setTime(16, 0)]);
        }

        return [$studio, $user, $maya, $program, $sessions];
    }

    private function bookedOn(ClassSession $session): ?Booking
    {
        return Booking::where('class_session_id', $session->id)->first();
    }

    private function day(ClassSession $session): string
    {
        return $session->starts_at->format('M j');
    }

    public function test_booking_every_week_books_the_weeks_ahead_and_keeps_going(): void
    {
        Mail::fake();
        [$studio, $user, $maya, , $s] = $this->weeklyClass();
        $membership = $this->membership($studio, $user, 1);
        $this->actingAs($user);

        $this->get("/{$studio->slug}/book/{$s[0]->id}")->assertOk()->assertSee('Book every week')->assertSee('this class every Tuesday');
        $this->post("/{$studio->slug}/book/{$s[0]->id}", ['attendee_id' => $maya->id, 'every_week' => '1'])
            ->assertRedirect("/{$studio->slug}/account")
            ->assertSessionHas('success', "Maya is booked into Kids Silks every week. Also booked: {$this->day($s[1])}, {$this->day($s[2])} and {$this->day($s[3])}. We’ll keep booking a few weeks ahead while your membership covers it.");

        // This week from the form, then the next three weeks on the membership, without an email each.
        $this->assertSame('web', $this->bookedOn($s[0])->source);
        foreach ([1, 2, 3] as $i) {
            $this->assertSame(['weekly', 'booked', $membership->id], [$this->bookedOn($s[$i])->source, $this->bookedOn($s[$i])->status, $this->bookedOn($s[$i])->entitlement_id]);
        }
        $this->assertNull($this->bookedOn($s[4]), 'four weeks ahead at most');
        $this->assertCount(1, Mail::queued(StudioMessage::class, fn ($m) => $m->kind === 'booked'));
        $started = Mail::queued(StudioMessage::class, fn ($m) => $m->kind === 'weekly_started')->sole();
        $this->assertSame('Maya is booked every week', $started->headline);
        $this->assertSame('Tuesdays at 4:00 PM', $started->details['When']);
        $this->assertSame(implode(', ', array_map(fn ($x) => $this->day($x), array_slice($s, 0, 4))), $started->details['Booked so far']);
        $weekly = WeeklyBooking::sole();
        $this->assertSame('Booked every week into Kids Silks', DomainEvent::where('type', 'weekly.started')->sole()->label());

        $this->get("/{$studio->slug}/account")->assertOk()->assertSee('Every week')->assertSee('Tuesdays at 4:00 PM')
            ->assertSee("/{$studio->slug}/weekly/{$weekly->id}/stop");

        // A week she can't make stays cancelled; a week later, the next week is booked.
        $this->post("/{$studio->slug}/bookings/{$this->bookedOn($s[1])->id}/cancel")->assertSessionHas('success');
        $this->assertSame(0, app(WeeklyBookings::class)->fillAll());
        $this->travel(7)->days();
        $this->artisan('loft:housekeeping')->expectsOutputToContain('Weekly bookings made: 1.');
        $this->assertSame('cancelled', $this->bookedOn($s[1])->status);
        $this->assertSame('weekly', $this->bookedOn($s[4])->source);
        $this->assertNull($this->bookedOn($s[5]));
        $this->assertCount(1, Mail::queued(StudioMessage::class, fn ($m) => $m->kind === 'booked'));

        // Stopping keeps what's booked and books nothing more.
        $this->post("/{$studio->slug}/weekly/{$weekly->id}/stop")->assertSessionHas('success', 'Stopped booking Maya into Kids Silks every week. Classes already booked stay booked; cancel any you can’t make.');
        $this->assertSame('member', $weekly->fresh()->stopped_reason);
        $this->travel(7)->days();
        $this->assertSame(0, app(WeeklyBookings::class)->fillAll());
        $this->assertNull($this->bookedOn($s[5]));
        $this->assertSame('booked', $this->bookedOn($s[4])->status);
        $this->get("/{$studio->slug}/account")->assertDontSee("/weekly/{$weekly->id}/stop");
    }

    public function test_it_needs_a_membership_never_spends_credits_and_respects_the_weekly_limit(): void
    {
        Mail::fake();
        [$studio, $user, $maya, , $s] = $this->weeklyClass();
        $pack = $this->credits($studio, $user, 5);
        $this->actingAs($user);

        // A pack alone: no offer, and asking anyway books just this class.
        $this->get("/{$studio->slug}/book/{$s[0]->id}")->assertOk()->assertDontSee('Book every week');
        $this->post("/{$studio->slug}/book/{$s[0]->id}", ['attendee_id' => $maya->id, 'every_week' => '1'])
            ->assertSessionHas('success', 'Maya is booked for Kids Silks!')
            ->assertSessionHas('warning', 'Booking every week needs a monthly membership that covers this class.');
        $this->assertSame(0, WeeklyBooking::count());
        $first = $this->bookedOn($s[0]);
        $this->get("/{$studio->slug}/account")->assertDontSee("/bookings/{$first->id}/weekly");

        // With a 1-a-week membership, it can be turned on from the account. The week Maya already
        // used her membership on another class is skipped rather than paid from the pack. (Same day,
        // earlier, so the two classes share a Monday-to-Sunday week whatever day the test runs on.)
        $membership = $this->membership($studio, $user, 1);
        $other = $this->classSession($this->program($studio, ['title' => 'Stretch']), ['starts_at' => $s[2]->starts_at->copy()->subHours(2)]);
        $this->post("/{$studio->slug}/book/{$other->id}", ['attendee_id' => $maya->id])->assertSessionHas('success');
        $this->assertSame($membership->id, $this->bookedOn($other)->entitlement_id);
        $this->get("/{$studio->slug}/account")->assertSee("/bookings/{$first->id}/weekly");
        $this->post("/{$studio->slug}/bookings/{$first->id}/weekly")
            ->assertSessionHas('success', "Maya is booked into Kids Silks every week. Also booked: {$this->day($s[1])} and {$this->day($s[3])}. We’ll keep booking a few weeks ahead while your membership covers it.");
        $this->assertNull($this->bookedOn($s[2]));
        $this->assertSame(4, $pack->fresh()->credits_remaining, 'only the first class came from the pack');
        $this->assertSame($first->entitlement_id, $pack->id);

        // Asking again doesn't start a second one; someone else's booking can't be used.
        $this->post("/{$studio->slug}/bookings/{$first->id}/weekly")->assertSessionHas('success');
        $this->assertSame(1, WeeklyBooking::count());
        $stranger = $this->userIn($studio);
        $this->actingAs($stranger)->post("/{$studio->slug}/bookings/{$first->id}/weekly")->assertNotFound();
        $this->post("/{$studio->slug}/weekly/".WeeklyBooking::sole()->id.'/stop')->assertNotFound();

        // Ticked, then sent to answer questions first: still ticked on the way back.
        $leo = $this->attendee($studio, $user, ['first_name' => 'Leo', 'health_answered_at' => null]);
        $this->assertContains('health', $leo->questionsNeeded($studio));
        $back = $this->actingAs($user)->post("/{$studio->slug}/book/{$s[1]->id}", ['attendee_id' => $leo->id, 'every_week' => '1'])->assertRedirectContains('/questions')->headers->get('Location');
        parse_str((string) parse_url($back, PHP_URL_QUERY), $q);
        $this->assertStringContainsString('every_week=1', $q['return']);
        $this->get($q['return'])->assertOk()->assertSee('name="every_week" value="1" checked', false);
        $this->get("/{$studio->slug}/book/{$s[1]->id}")->assertOk()->assertDontSee('name="every_week" value="1" checked', false);

        // An event isn't a weekly class.
        $event = $this->classSession($this->program($studio, ['type' => 'event', 'weekday' => null]), ['starts_at' => now()->addDays(3)]);
        $this->post("/{$studio->slug}/book/{$event->id}", ['attendee_id' => $maya->id, 'every_week' => '1'])
            ->assertSessionHas('warning', 'Only weekly classes can be booked every week.');
    }

    public function test_an_in_person_month_is_booked_only_as_far_as_it_runs(): void
    {
        Mail::fake();
        [$studio, $user, $maya, , $s] = $this->weeklyClass();
        $monthly = $this->plan($studio, ['name' => 'Monthly', 'kind' => 'subscription', 'billing_interval' => 'month', 'credits' => null, 'price_cents' => 12000]);
        $admin = $this->userIn($studio, 'admin');
        $grant = "/{$studio->slug}/admin/members/{$user->id}/plans";
        $this->actingAs($admin)->post($grant, ['plan_id' => $monthly->id, 'method' => 'cash', 'ends_on' => now()->addDays(10)->toDateString()])->assertSessionHas('success');

        $this->actingAs($user)->post("/{$studio->slug}/book/{$s[0]->id}", ['attendee_id' => $maya->id, 'every_week' => '1'])
            ->assertSessionHas('success', "Maya is booked into Kids Silks every week. Also booked: {$this->day($s[1])}. We’ll keep booking a few weeks ahead while your membership covers it.");
        $this->assertNull($this->bookedOn($s[2]), 'past the date the cash month runs to');

        // Next month is paid at the desk: the weeks it covers are booked on the next run.
        $this->actingAs($admin)->post($grant, ['plan_id' => $monthly->id, 'method' => 'cash', 'ends_on' => now()->addDays(40)->toDateString()])->assertSessionHas('success');
        $this->assertSame(2, app(WeeklyBookings::class)->fillAll());
        $next = Entitlement::latest('id')->first();
        $this->assertSame([$next->id, $next->id], [$this->bookedOn($s[2])->entitlement_id, $this->bookedOn($s[3])->entitlement_id]);
    }

    public function test_staff_see_and_stop_it_and_removal_ends_it(): void
    {
        Mail::fake();
        [$studio, $user, $maya, $program, $s] = $this->weeklyClass();
        $this->membership($studio, $user);
        $first = app(Bookings::class)->book($s[0], $maya, $user->id, 'web', null);
        $weekly = app(WeeklyBookings::class)->start($maya, $program, $user, $first)['weekly'];
        $page = "/{$studio->slug}/admin/members/{$user->id}";

        $instructor = $this->userIn($studio, 'instructor');
        $this->actingAs($instructor)->post("/{$studio->slug}/admin/weekly/{$weekly->id}/stop")->assertForbidden();
        $this->assertTrue($weekly->fresh()->isActive());

        $admin = $this->userIn($studio, 'admin');
        $this->actingAs($admin)->get($page)->assertOk()->assertSee('Booked every week')->assertSee('Kids Silks')->assertSee('Tuesdays at 4:00 PM');
        $this->from($page)->post("/{$studio->slug}/admin/weekly/{$weekly->id}/stop")->assertRedirect($page)->assertSessionHas('success');
        $this->assertSame('staff', $weekly->fresh()->stopped_reason);
        $this->assertSame('Stopped booking every week into Kids Silks (by staff)', DomainEvent::where('type', 'weekly.stopped')->sole()->label());
        $this->get($page)->assertDontSee("/admin/weekly/{$weekly->id}/stop")->assertSee('Stopped booking every week into Kids Silks (by staff)');

        // On again, then removed from the studio: it stops with everything else.
        $again = app(WeeklyBookings::class)->start($maya, $program, $user)['weekly'];
        $this->assertNotSame($weekly->id, $again->id);
        $this->from($page)->delete($page)->assertSessionHas('success');
        $this->assertSame('removed', $again->fresh()->stopped_reason);
        $this->assertSame(0, app(WeeklyBookings::class)->fillAll());

        // Another studio's admin can't reach it.
        $other = $this->studio();
        $this->actingAs($this->userIn($other, 'admin'))->post("/{$other->slug}/admin/weekly/{$again->id}/stop")->assertNotFound();
    }

    public function test_a_month_paid_in_person_carries_on_online_from_when_it_ends(): void
    {
        Mail::fake();
        $checkouts = [];
        $objects = [];
        $this->fakeStripe(['api.stripe.com/*' => function (Request $request) use (&$checkouts, &$objects) {
            $path = Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/v1/');
            if ($request->method() === 'POST' && $path === 'customers') {
                return Http::response(['id' => 'cus_member']);
            }
            if ($request->method() === 'POST' && $path === 'checkout/sessions') {
                $checkouts[] = $request->data();

                return Http::response(['id' => 'cs_new', 'url' => 'https://checkout.stripe.com/c/cs_new']);
            }
            if ($request->method() === 'POST') {
                return Http::response(['id' => basename($path)]);
            }

            return isset($objects[$path]) ? Http::response($objects[$path]) : Http::response(['error' => ['message' => 'No such object']], 404);
        }]);
        $studio = $this->studio(['name' => 'Skyline', 'stripe_account_id' => 'acct_S', 'stripe_charges_enabled' => true, 'timezone' => 'UTC']);
        $monthly = $this->plan($studio, ['name' => 'Monthly', 'kind' => 'subscription', 'billing_interval' => 'month', 'price_cents' => 12000, 'credits' => null, 'stripe_price_id' => 'price_m']);
        $priya = $this->userIn($studio, 'member');
        $this->actingAs($this->userIn($studio, 'admin'))
            ->post("/{$studio->slug}/admin/members/{$priya->id}/plans", ['plan_id' => $monthly->id, 'method' => 'cash'])->assertSessionHas('success');
        $cash = Entitlement::where('user_id', $priya->id)->sole();
        $this->assertNotNull($cash->expires_at);

        $this->actingAs($priya)->get("/{$studio->slug}/plans")->assertOk()
            ->assertSee('Keep it going')->assertSee('your card is first charged on')->assertDontSee('moved to Loft');
        $this->post("/{$studio->slug}/checkout/{$monthly->id}")->assertRedirect('https://checkout.stripe.com/c/cs_new');
        $this->assertSame($cash->expires_at->getTimestamp(), $checkouts[0]['subscription_data']['trial_end']);
        $this->assertSame($cash->id, $checkouts[0]['subscription_data']['metadata']['continues_entitlement_id']);

        $meta = $checkouts[0]['metadata'];
        $objects['checkout/sessions/cs_new'] = ['id' => 'cs_new', 'mode' => 'subscription', 'status' => 'complete', 'payment_status' => 'no_payment_required',
            'subscription' => 'sub_new', 'customer' => 'cus_member', 'metadata' => $meta];
        $objects['subscriptions/sub_new'] = ['id' => 'sub_new', 'customer' => 'cus_member', 'status' => 'trialing', 'current_period_end' => $cash->expires_at->getTimestamp(), 'metadata' => $meta];
        $objects['invoices/in_trial'] = ['id' => 'in_trial', 'subscription' => 'sub_new', 'total' => 0, 'billing_reason' => 'subscription_create', 'lines' => ['data' => []]];
        $this->postWebhook(['id' => 'evt_cs', 'type' => 'checkout.session.completed', 'account' => 'acct_S', 'data' => ['object' => ['id' => 'cs_new']]])->assertOk();
        $this->postWebhook(['id' => 'evt_in', 'type' => 'invoice.paid', 'account' => 'acct_S', 'data' => ['object' => ['id' => 'in_trial']]])->assertOk();

        $this->assertSame('expired', $cash->refresh()->status);
        $this->assertStringContainsString('carried on, now paid online', DomainEvent::where('type', 'entitlement.ended')->sole()->label());
        $this->assertSame('active', Entitlement::where('stripe_subscription_id', 'sub_new')->sole()->status);
    }

    public function test_a_limit_of_one_reads_one_class_a_week(): void
    {
        $studio = $this->studio();
        $this->plan($studio, ['name' => 'Once a week', 'kind' => 'subscription', 'billing_interval' => 'month', 'credits' => null, 'weekly_limit' => 1]);
        $this->plan($studio, ['name' => 'Twice a week', 'kind' => 'subscription', 'billing_interval' => 'month', 'credits' => null, 'weekly_limit' => 2]);

        $this->get("/{$studio->slug}/plans")->assertOk()->assertSee('1 class a week')->assertSee('Up to 2 classes a week')->assertDontSee('1 classes');
        $this->assertSame('Unlimited classes', Plan::weeklyLabel(null));
    }
}
