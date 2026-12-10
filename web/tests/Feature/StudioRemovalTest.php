<?php

namespace Tests\Feature;

use App\Mail\StudioMessage;
use App\Models\AccessCredential;
use App\Models\Attendee;
use App\Models\Booking;
use App\Models\DomainEvent;
use App\Models\Order;
use App\Models\Series;
use App\Models\SeriesEnrollment;
use App\Models\StudioUser;
use App\Models\WaiverSignature;
use App\Services\SeriesSignups;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Remove from studio (decision 51). */
class StudioRemovalTest extends TestCase
{
    public function test_an_admin_removes_a_member_from_the_studio_only(): void
    {
        Mail::fake();
        $this->fakeStripe(['api.stripe.com/v1/subscriptions/sub_live' => Http::response(['id' => 'sub_live', 'status' => 'canceled'])]);
        $studio = $this->studio(['name' => 'Skyline', 'stripe_account_id' => 'acct_studio', 'stripe_charges_enabled' => true]);
        $elsewhere = $this->studio();
        $admin = $this->userIn($studio, 'admin');
        $priya = $this->userIn($studio, 'member', ['first_name' => 'Priya', 'last_name' => 'Shah']);
        $elsewhere->studioUsers()->create(['user_id' => $priya->id, 'role' => 'member']);
        $self = $this->attendee($studio, $priya, ['first_name' => 'Priya', 'is_self' => true]);
        $leo = $this->attendee($studio, $priya, ['first_name' => 'Leo']);
        $there = $this->attendee($elsewhere, $priya);
        $renewing = $this->membership($studio, $priya, null, ['stripe_subscription_id' => 'sub_live']);
        $pack = $this->credits($studio, $priya, 5, ['credits_remaining' => 3]);
        $keptThere = $this->credits($elsewhere, $priya);
        $tag = AccessCredential::create(['studio_id' => $studio->id, 'attendee_id' => $leo->id, 'kind' => 'tag', 'value_hash' => AccessCredential::hash('04A23B4C5D'), 'value_last4' => '4C5D']);

        // Priya holds the only seat in Thursday's class; a neighbor is waiting. Leo is waitlisted for Friday.
        $program = $this->program($studio);
        $thursday = $this->classSession($program, ['capacity' => 1, 'starts_at' => now()->addDays(2)]);
        $friday = $this->classSession($program, ['capacity' => 1, 'starts_at' => now()->addDays(3)]);
        $past = $this->classSession($program, ['starts_at' => now()->subWeek()]);
        $seat = Booking::create(['studio_id' => $studio->id, 'class_session_id' => $thursday->id, 'attendee_id' => $self->id, 'user_id' => $priya->id, 'entitlement_id' => $pack->id, 'status' => 'booked', 'booked_at' => now()]);
        $queued = Booking::create(['studio_id' => $studio->id, 'class_session_id' => $friday->id, 'attendee_id' => $leo->id, 'user_id' => $priya->id, 'status' => 'waitlisted', 'position' => 1, 'booked_at' => now()]);
        $attended = Booking::create(['studio_id' => $studio->id, 'class_session_id' => $past->id, 'attendee_id' => $self->id, 'user_id' => $priya->id, 'status' => 'attended', 'booked_at' => now()->subWeek()]);
        $neighbor = $this->userIn($studio);
        $waiting = Booking::create(['studio_id' => $studio->id, 'class_session_id' => $thursday->id, 'attendee_id' => $this->attendee($studio, $neighbor)->id, 'user_id' => $neighbor->id, 'status' => 'waitlisted', 'position' => 1, 'booked_at' => now()]);

        // A free series Leo is in.
        $seriesProgram = $this->program($studio, ['title' => 'Silks Level 1']);
        foreach (range(1, 4) as $week) {
            $this->classSession($seriesProgram, ['starts_at' => now()->addWeeks($week)]);
        }
        $series = Series::create(['studio_id' => $studio->id, 'program_id' => $seriesProgram->id, 'name' => 'Silks Level 1', 'price_cents' => 0,
            'starts_on' => $studio->local(now()->addWeek())->toDateString(), 'ends_on' => $studio->local(now()->addWeeks(4))->toDateString()]); // the studio's dates
        $series->attachSessions();
        $this->assertNull(app(SeriesSignups::class)->checkout($series, $leo, $priya, 'https://loft.test/done', 'https://loft.test/back'));
        $this->assertSame(4, Booking::where('attendee_id', $leo->id)->whereHas('classSession', fn ($q) => $q->where('program_id', $seriesProgram->id))->where('status', 'booked')->count());

        // Records the studio keeps.
        $order = Order::create(['studio_id' => $studio->id, 'number' => 1001, 'user_id' => $priya->id, 'channel' => 'online', 'method' => 'stripe', 'status' => 'paid',
            'currency' => 'usd', 'subtotal_cents' => 5000, 'total_cents' => 5000, 'paid_at' => now()->subMonth()]);
        $waiver = $this->waiver($studio, ['is_active' => false]); // an old waiver; an active one would hold the neighbor back
        $signature = WaiverSignature::create(['studio_id' => $studio->id, 'waiver_id' => $waiver->id, 'waiver_version' => 1, 'attendee_id' => $self->id,
            'signed_by_user_id' => $priya->id, 'signed_name' => 'Priya Shah', 'attendee_name' => 'Priya Shah', 'signed_at' => now()->subMonth()]);
        Mail::fake(); // only what removal sends

        $page = "/{$studio->slug}/admin/members/{$priya->id}";
        $this->actingAs($admin)->get($page)->assertOk()
            ->assertSee('Remove from studio')
            ->assertSee('6 upcoming classes are cancelled, and the waitlist moves up')
            ->assertSee('Withdrawn from Silks Level 1')
            ->assertSee('Their check-in tag stops working')
            ->assertSee('Their Loft account stays');

        $this->delete($page)
            ->assertRedirect("/{$studio->slug}/admin/members")
            ->assertSessionHas('success', 'Priya Shah has been removed from Skyline: 6 upcoming classes cancelled, 2 plans ended.');

        // Out of this studio only.
        $this->assertNull(StudioUser::where('studio_id', $studio->id)->where('user_id', $priya->id)->first());
        $this->assertSame('member', $priya->fresh()->membershipIn($elsewhere)?->role);
        $this->assertSame('active', $there->fresh()->status);
        $this->assertSame('active', $keptThere->fresh()->status);
        $this->get($page)->assertNotFound();

        // Billing stopped on the studio's own Stripe account; plans ended.
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === 'https://api.stripe.com/v1/subscriptions/sub_live' && $r->header('Stripe-Account') === ['acct_studio']);
        $this->assertSame(['cancelled', 'cancelled'], [$renewing->fresh()->status, $pack->fresh()->status]);

        // Classes cancelled, the seat went to the waitlist, history kept.
        $this->assertSame(['cancelled', 'cancelled', 'attended'], [$seat->fresh()->status, $queued->fresh()->status, $attended->fresh()->status]);
        $this->assertSame('booked', $waiting->fresh()->status);
        $this->assertSame(['withdrawn', 0], [SeriesEnrollment::sole()->status, Booking::where('attendee_id', $leo->id)->where('status', 'booked')->count()]);
        $this->assertSame(['archived', 'archived'], [$self->fresh()->status, $leo->fresh()->status]);
        $this->assertNotNull($tag->fresh()->revoked_at);
        $this->assertModelExists($order);
        $this->assertModelExists($signature);
        $this->assertModelExists($priya);

        // One email to Priya (and the neighbor hears they're in), and the activity log.
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->hasTo($priya->email), 1);
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'promoted' && $m->hasTo($neighbor->email));
        Mail::assertQueued(StudioMessage::class, fn (StudioMessage $m) => $m->kind === 'removed_from_studio' && $m->hasTo($priya->email)
            && $m->headline === 'Your membership has ended' && $m->details['Classes cancelled'] === '6' && $m->details['Series'] === 'Silks Level 1');
        $event = DomainEvent::where('type', 'member.removed')->sole();
        $this->assertSame([$priya->id, $admin->id, 6, 2, 1], [$event->user_id, $event->payload['by'], $event->payload['classes_cancelled'], $event->payload['plans_ended'], $event->payload['series_withdrawn']]);
        $this->assertSame('Removed from the studio', $event->label());

        // They can join again, starting fresh.
        $this->actingAs($priya)->post("/{$studio->slug}/join")->assertRedirect();
        $this->assertSame('member', $priya->fresh()->membershipIn($studio)?->role);
    }

    public function test_a_stripe_failure_changes_nothing(): void
    {
        Mail::fake();
        $this->fakeStripe(['api.stripe.com/v1/subscriptions/sub_live' => Http::sequence()
            ->push(['error' => ['message' => 'Something went wrong']], 500)
            ->push(['id' => 'sub_live', 'status' => 'active'])]);
        $studio = $this->studio(['stripe_account_id' => 'acct_studio']);
        $admin = $this->userIn($studio, 'admin');
        $member = $this->userIn($studio);
        $renewing = $this->membership($studio, $member, null, ['stripe_subscription_id' => 'sub_live']);
        $booking = Booking::create(['studio_id' => $studio->id, 'class_session_id' => $this->classSession($this->program($studio))->id,
            'attendee_id' => $this->attendee($studio, $member)->id, 'user_id' => $member->id, 'status' => 'booked', 'booked_at' => now()]);

        $this->actingAs($admin)->from("/{$studio->slug}/admin/members/{$member->id}")
            ->delete("/{$studio->slug}/admin/members/{$member->id}")
            ->assertRedirect("/{$studio->slug}/admin/members/{$member->id}")
            ->assertSessionHas('error', fn ($e) => str_starts_with($e, 'Stripe wouldn’t cancel their membership, so nothing was changed'));

        $this->assertSame('member', $member->fresh()->membershipIn($studio)?->role);
        $this->assertSame(['active', 'booked'], [$renewing->fresh()->status, $booking->fresh()->status]);
        $this->assertSame(0, DomainEvent::where('type', 'member.removed')->count());
        Mail::assertNothingQueued();
    }

    public function test_staff_are_removed_on_the_staff_page_and_instructors_cannot_remove_anyone(): void
    {
        $studio = $this->studio();
        $admin = $this->userIn($studio, 'admin');
        $instructor = $this->userIn($studio, 'instructor');
        $member = $this->userIn($studio);

        $this->actingAs($admin)->get("/{$studio->slug}/admin/members/{$instructor->id}")->assertOk()->assertDontSee('Remove from studio');
        $this->from("/{$studio->slug}/admin/members/{$instructor->id}")->delete("/{$studio->slug}/admin/members/{$instructor->id}")
            ->assertSessionHas('error', 'Staff are removed on the Staff page.');
        $this->assertSame('instructor', $instructor->fresh()->membershipIn($studio)?->role);

        $this->actingAs($instructor)->delete("/{$studio->slug}/admin/members/{$member->id}")->assertForbidden();
        $this->assertSame('member', $member->fresh()->membershipIn($studio)?->role);

        // A member of another studio isn't found here.
        $stranger = $this->userIn($this->studio());
        $this->actingAs($admin)->delete("/{$studio->slug}/admin/members/{$stranger->id}")->assertNotFound();
    }

    public function test_someone_with_nothing_booked_is_removed_without_an_email(): void
    {
        Mail::fake();
        $studio = $this->studio(['name' => 'Skyline']);
        $admin = $this->userIn($studio, 'admin');
        $member = $this->userIn($studio, 'member', ['first_name' => 'Sam', 'last_name' => 'Ortiz']);
        $this->attendee($studio, $member, ['is_self' => true]);
        $this->credits($studio, $member, 5, ['status' => 'expired']);

        $this->actingAs($admin)->get("/{$studio->slug}/admin/members/{$member->id}")->assertOk()
            ->assertSee('Remove from studio')->assertDontSee('They get one email');
        $this->delete("/{$studio->slug}/admin/members/{$member->id}")
            ->assertSessionHas('success', 'Sam Ortiz has been removed from Skyline.');

        $this->assertNull($member->fresh()->membershipIn($studio)?->role);
        $this->assertSame(0, Attendee::where('user_id', $member->id)->where('status', 'active')->count());
        Mail::assertNothingQueued();
    }
}
