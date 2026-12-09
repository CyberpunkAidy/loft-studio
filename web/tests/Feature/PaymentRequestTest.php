<?php

namespace Tests\Feature;

use App\Mail\StudioMessage;
use App\Models\DomainEvent;
use App\Models\Entitlement;
use App\Models\PaymentRequest;
use App\Models\Plan;
use App\Models\Studio;
use App\Models\User;
use App\Services\PaymentRequests;
use App\Services\StudioRemoval;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Send a plan to pay (decision 52). */
class PaymentRequestTest extends TestCase
{
    /** @return array{Studio, User, User, Plan} */
    private function setUpStudio(array $studio = []): array
    {
        $studio = $this->studio($studio + ['name' => 'Skyline', 'stripe_account_id' => 'acct_A', 'stripe_charges_enabled' => true]);
        $admin = $this->userIn($studio, 'admin', ['first_name' => 'Dana']);
        $member = $this->userIn($studio, 'member', ['first_name' => 'Priya', 'last_name' => 'Shah', 'email' => 'priya@example.com']);
        $plan = $this->plan($studio, ['name' => 'Ten Class Pack', 'credits' => 10, 'price_cents' => 18000, 'stripe_price_id' => 'price_pack']);

        return [$studio, $admin, $member, $plan];
    }

    public function test_staff_send_a_plan_and_the_member_pays_without_signing_in(): void
    {
        Mail::fake();
        $this->fakeStripe([
            'api.stripe.com/v1/customers' => Http::response(['id' => 'cus_1']),
            'api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_req', 'url' => 'https://checkout.stripe.com/c/pay/cs_req']),
        ]);
        [$studio, $admin, $member, $plan] = $this->setUpStudio();
        $this->plan($studio, ['name' => 'Cash only pass']); // not in Stripe, so not offered

        $page = "/{$studio->slug}/admin/members/{$member->id}";
        $html = $this->actingAs($admin)->get($page)->assertOk()->assertSee('Send a plan to pay')->getContent();
        $card = substr($html, strpos($html, 'id="send-plan"'));
        $card = substr($card, 0, strpos($card, '</form>'));
        $this->assertStringContainsString('Ten Class Pack · $180.00', $card);
        $this->assertStringNotContainsString('Cash only pass', $card);
        $this->post("{$page}/requests", ['request_plan_id' => $plan->id, 'request_note' => 'The pack we talked about!'])
            ->assertSessionHas('success', 'Sent “Ten Class Pack” to priya@example.com. It’s on their account once they pay.');

        $request = PaymentRequest::sole();
        $this->assertSame(['open', $admin->id, 'The pack we talked about!'], [$request->status, $request->requested_by, $request->note]);
        $this->assertTrue($request->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'payment_request' && $m->hasTo('priya@example.com')
            && $m->headline === 'Ten Class Pack is ready for you' && $m->actionLabel === 'Pay now' && $m->actionUrl === $request->url()
            && $m->details['Price'] === '$180.00' && in_array('“The pack we talked about!”', $m->lines, true)
            && str_starts_with($m->lines[0], 'Dana at Skyline has set up Ten Class Pack for you.'));
        $this->assertSame('Sent Ten Class Pack to pay online', DomainEvent::where('type', 'payment_request.sent')->sole()->label());
        $this->get($page)->assertSee('Waiting for payment')->assertSee('Copy link');

        // The emailed link works without signing in.
        Auth::logout();
        $this->get($request->url())->assertOk()
            ->assertSee('Ten Class Pack')->assertSee('For Priya, from Skyline.')->assertSee('“The pack we talked about!”', false)->assertSee('Pay $180.00');
        $this->post($request->url())->assertRedirect('https://checkout.stripe.com/c/pay/cs_req');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/checkout/sessions')
            && $r['customer'] === 'cus_1'
            && $r['metadata']['loft_payment_request_id'] == $request->id && $r['metadata']['loft_user_id'] == $member->id && $r['metadata']['loft_plan_id'] == $plan->id
            && str_contains($r['success_url'], "/{$studio->slug}/pay/{$request->id}/done?") && str_ends_with($r['success_url'], '&session_id={CHECKOUT_SESSION_ID}')
            && $r['cancel_url'] === $request->url());

        // Back from Stripe, paid: the plan is theirs and the request is closed.
        $this->fakeStripe(['api.stripe.com/v1/checkout/sessions/cs_req' => Http::response([
            'id' => 'cs_req', 'mode' => 'payment', 'status' => 'complete', 'payment_status' => 'paid', 'customer' => 'cus_1',
            'metadata' => ['loft_studio_id' => $studio->id, 'loft_plan_id' => $plan->id, 'loft_user_id' => $member->id, 'session_id' => 0, 'attendee_id' => 0, 'loft_payment_request_id' => $request->id],
        ])]);
        $done = URL::signedRoute('studio.pay.done', ['studio' => $studio, 'paymentRequest' => $request]).'&session_id=cs_req';
        $this->get($done)->assertRedirect($request->url())->assertSessionHas('success', 'Payment received. Thank you!');
        $entitlement = Entitlement::sole();
        $this->assertSame([$member->id, $plan->id, 10], [$entitlement->user_id, $entitlement->plan_id, $entitlement->credits_remaining]);
        $request->refresh();
        $this->assertSame(['paid', $entitlement->id], [$request->status, $request->entitlement_id]);
        $this->get($request->url())->assertSee('Ten Class Pack is on your account')->assertDontSee('Pay $180.00');

        // Paid once only, and the done page can't be reached without the signature.
        $this->post($request->url())->assertRedirect($request->url());
        $this->get("/{$studio->slug}/pay/{$request->id}/done?session_id=cs_req")->assertForbidden();
        $this->assertSame(1, Entitlement::count());
    }

    public function test_links_must_be_signed_and_belong_to_the_studio(): void
    {
        Mail::fake();
        [$studio, $admin, $member, $plan] = $this->setUpStudio();
        $request = app(PaymentRequests::class)->send($studio, $member, $plan, $admin);

        $this->get("/{$studio->slug}/pay/{$request->id}")->assertForbidden();
        $this->post("/{$studio->slug}/pay/{$request->id}")->assertForbidden();
        $someoneElse = app(PaymentRequests::class)->send($studio, $this->userIn($studio), $plan, $admin);
        $this->get(str_replace("/pay/{$request->id}?", "/pay/{$someoneElse->id}?", $request->url()))->assertForbidden();
        $other = $this->studio();
        $this->get(URL::signedRoute('studio.pay', ['studio' => $other, 'paymentRequest' => $request->id]))->assertNotFound();
    }

    public function test_the_member_sees_it_on_their_account_and_staff_can_cancel_or_send_again(): void
    {
        Mail::fake();
        [$studio, $admin, $member, $plan] = $this->setUpStudio();
        $requests = app(PaymentRequests::class);
        $first = $requests->send($studio, $member, $plan, $admin);

        $this->actingAs($member)->get("/{$studio->slug}/account/billing")->assertOk()
            ->assertSee('Waiting for you to pay')->assertSee('Ten Class Pack')->assertSee($first->url(), false);

        // Sending the same plan again replaces the open link.
        $second = $requests->send($studio, $member, $plan, $admin);
        $this->assertSame(['cancelled', 'open'], [$first->fresh()->status, $second->fresh()->status]);
        $this->get($first->url())->assertSee('was cancelled by the studio')->assertDontSee('Pay $180.00');

        // Staff cancel it; instructors can't.
        $instructor = $this->userIn($studio, 'instructor');
        $this->actingAs($instructor)->delete("/{$studio->slug}/admin/payment-requests/{$second->id}")->assertForbidden();
        $this->actingAs($instructor)->post("/{$studio->slug}/admin/members/{$member->id}/requests", ['request_plan_id' => $plan->id])->assertForbidden();
        $this->actingAs($admin)->delete("/{$studio->slug}/admin/payment-requests/{$second->id}")
            ->assertSessionHas('success', 'Cancelled. The link for “Ten Class Pack” no longer works.');
        $this->assertSame('cancelled', $second->fresh()->status);
        $this->actingAs($member)->get("/{$studio->slug}/account/billing")->assertDontSee('Waiting for you to pay');

        // A link expires after a week.
        $third = $requests->send($studio, $member, $plan, $admin);
        $this->travel(PaymentRequest::DAYS + 1)->days();
        $this->get($third->url())->assertSee('This link has expired')->assertDontSee('Pay $180.00');
        $this->post($third->url())->assertRedirect($third->url());
        $this->assertSame('Expired', $third->fresh()->stateLabel());
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'payment_request', 3);
    }

    public function test_only_plans_that_can_be_paid_online(): void
    {
        [$studio, $admin, $member, $plan] = $this->setUpStudio(['stripe_account_id' => null, 'stripe_charges_enabled' => false]);
        $page = "/{$studio->slug}/admin/members/{$member->id}";

        $this->actingAs($admin)->get($page)->assertOk()->assertSee('Connect Stripe');
        $this->post("{$page}/requests", ['request_plan_id' => $plan->id])
            ->assertSessionHas('error', 'Connect Stripe under Payments first, so members can pay online.');

        $studio->update(['stripe_account_id' => 'acct_A', 'stripe_charges_enabled' => true]);
        $retired = $this->plan($studio, ['name' => 'Old pack', 'active' => false, 'stripe_price_id' => 'price_old']);
        $this->post("{$page}/requests", ['request_plan_id' => $retired->id])
            ->assertSessionHas('error', '“Old pack” isn’t for sale online. Check it under Plans.');
        $this->post("{$page}/requests", ['request_plan_id' => $this->plan($this->studio())->id])->assertSessionHasErrors('request_plan_id');
        $this->assertSame(0, PaymentRequest::count());
    }

    public function test_removing_a_member_cancels_their_links(): void
    {
        Mail::fake();
        [$studio, $admin, $member, $plan] = $this->setUpStudio();
        $request = app(PaymentRequests::class)->send($studio, $member, $plan, $admin);

        app(StudioRemoval::class)->remove($studio, $member, $admin);

        $this->assertSame('cancelled', $request->fresh()->status);
        $this->get($request->url())->assertSee('was cancelled by the studio');
    }
}
