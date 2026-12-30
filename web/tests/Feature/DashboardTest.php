<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Models\Studio;
use App\Models\WaiverOverride;
use App\Services\DomainEvents;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The admin dashboard (decision 58): needs attention, the next 7 days, recent activity and the new numbers. */
class DashboardTest extends TestCase
{
    private function page(Studio $studio): string
    {
        return "/{$studio->slug}/admin";
    }

    public function test_needs_attention_lists_what_to_act_on(): void
    {
        $studio = $this->studio(['timezone' => 'UTC']);
        $admin = $this->userIn($studio, 'admin');
        $monthly = $this->plan($studio, ['name' => 'Monthly', 'kind' => 'subscription', 'billing_interval' => 'month', 'credits' => null]);

        // A card that was declined.
        $dana = $this->userIn($studio, 'member', ['first_name' => 'Dana', 'last_name' => 'Walsh']);
        $this->membership($studio, $dana, null, ['plan_id' => $monthly->id, 'status' => 'past_due', 'stripe_subscription_id' => 'sub_d']);

        // A cash month ending in 3 days; another whose next month is already recorded; one ending in 3 weeks.
        $alex = $this->userIn($studio, 'member', ['first_name' => 'Alex', 'last_name' => 'Kim']);
        $this->membership($studio, $alex, null, ['plan_id' => $monthly->id, 'expires_at' => now()->addDays(3)]);
        $renewed = $this->userIn($studio, 'member', ['first_name' => 'Rhea', 'last_name' => 'Park']);
        $this->membership($studio, $renewed, null, ['plan_id' => $monthly->id, 'expires_at' => now()->addDays(2)]);
        $this->membership($studio, $renewed, null, ['plan_id' => $monthly->id, 'expires_at' => now()->addDays(32)]);
        $later = $this->userIn($studio, 'member', ['first_name' => 'Mei', 'last_name' => 'Larsen']);
        $this->membership($studio, $later, null, ['plan_id' => $monthly->id, 'expires_at' => now()->addDays(21)]);

        // Booked on Thursday without signing; another let in by staff; another signed.
        $waiver = $this->waiver($studio);
        $session = $this->classSession($this->program($studio, ['title' => 'Aerial Conditioning']), ['starts_at' => now()->addDays(2)->setTime(18, 30)]);
        $casey = $this->userIn($studio, 'member', ['first_name' => 'Casey', 'last_name' => 'Nguyen']);
        $book = fn ($user, string $first) => Booking::create(['studio_id' => $studio->id, 'class_session_id' => $session->id, 'user_id' => $user->id,
            'attendee_id' => $this->attendee($studio, $user, ['first_name' => $first, 'last_name' => 'X'])->id, 'status' => 'booked', 'booked_at' => now()]);
        $book($casey, 'Casey');
        $let = $book($this->userIn($studio), 'Leo');
        WaiverOverride::create(['studio_id' => $studio->id, 'booking_id' => $let->id, 'waiver_id' => $waiver->id, 'staff_id' => $admin->id, 'reason' => 'Signed on paper']);
        $signed = $book($this->userIn($studio), 'Sam');
        $waiver->signatures()->create(['studio_id' => $studio->id, 'attendee_id' => $signed->attendee_id, 'user_id' => $signed->user_id, 'waiver_version' => $waiver->version, 'signed_name' => 'Sam', 'signed_at' => now()]);

        // A plan sent to pay, and an expired one.
        $sofia = $this->userIn($studio, 'member', ['first_name' => 'Sofia', 'last_name' => 'Garcia']);
        PaymentRequest::create(['studio_id' => $studio->id, 'user_id' => $sofia->id, 'plan_id' => $monthly->id, 'requested_by' => $admin->id, 'expires_at' => now()->addDays(5)]);
        PaymentRequest::create(['studio_id' => $studio->id, 'user_id' => $later->id, 'plan_id' => $monthly->id, 'requested_by' => $admin->id, 'expires_at' => now()->subDay()]);

        // Nothing from another studio.
        $other = $this->studio();
        $this->membership($other, $this->userIn($other, 'member', ['first_name' => 'Zed']), null, ['status' => 'past_due']);

        $html = $this->actingAs($admin)->get($this->page($studio))->assertOk()
            ->assertSeeInOrder(['Needs attention', 'Payments that failed', 'Dana Walsh', 'Monthly',
                'Memberships ending this week', 'Alex Kim', 'Monthly · ends '.now()->addDays(3)->format('D, M j'),
                'Booked without a signed waiver', 'Casey X', 'Aerial Conditioning · '.$session->starts_at->format('D g:i A'),
                'Waiting for them to pay', 'Sofia Garcia', 'Monthly · sent '.now()->format('M j')])
            ->assertSee("/{$studio->slug}/admin/members/{$alex->id}")
            ->assertSee("/{$studio->slug}/admin/sessions/{$session->id}")
            ->assertSee("/{$studio->slug}/admin/members/{$sofia->id}#send-plan")
            ->getContent();
        $attention = substr($html, strpos($html, 'Needs attention'));
        $attention = substr($attention, 0, strpos($attention, '</aside>'));
        foreach (['Rhea Park', 'Mei Larsen', 'Leo X', 'Sam X', 'Zed'] as $notListed) {
            $this->assertStringNotContainsString($notListed, $attention);
        }
    }

    public function test_long_lists_are_cut_short_and_a_quiet_studio_says_so(): void
    {
        $studio = $this->studio(['timezone' => 'UTC']);
        $admin = $this->userIn($studio, 'admin');
        $this->actingAs($admin)->get($this->page($studio))->assertOk()->assertSee('Nothing needs you right now');

        foreach (range(1, 7) as $i) {
            $this->membership($studio, $this->userIn($studio, 'member', ['first_name' => "Member{$i}"]), null, ['status' => 'past_due']);
        }
        $this->get($this->page($studio))->assertSee('and 2 more')->assertDontSee('Nothing needs you right now')
            ->assertSee('Member5')->assertDontSee('Member6');
    }

    public function test_the_next_seven_days_and_recent_activity(): void
    {
        $studio = $this->studio(['timezone' => 'UTC']);
        $admin = $this->userIn($studio, 'admin');
        $program = $this->program($studio, ['title' => 'Silks']);
        $tomorrow = now()->addDay()->startOfDay();
        $full = $this->classSession($program, ['starts_at' => $tomorrow->copy()->setTime(17, 0), 'capacity' => 2]);
        $this->classSession($program, ['starts_at' => $tomorrow->copy()->setTime(19, 0), 'capacity' => 10]);
        $this->classSession($program, ['starts_at' => $tomorrow->copy()->addDays(2)->setTime(17, 0), 'status' => 'cancelled']);
        $this->classSession($program, ['starts_at' => $tomorrow->copy()->addDays(9)->setTime(17, 0)]); // beyond the week
        $members = collect(range(1, 3))->map(fn ($i) => $this->userIn($studio, 'member', ['first_name' => "Person{$i}", 'last_name' => 'Lee']));
        foreach ($members as $i => $m) {
            Booking::create(['studio_id' => $studio->id, 'class_session_id' => $full->id, 'user_id' => $m->id, 'attendee_id' => $this->attendee($studio, $m)->id,
                'status' => $i < 2 ? 'booked' : 'waitlisted', 'position' => $i < 2 ? null : 1, 'booked_at' => now()]);
        }

        $events = app(DomainEvents::class);
        $events->record('member.joined', $studio, [], $members[0]->id);
        $gone = $this->userIn($studio, 'member', ['first_name' => 'Gone', 'last_name' => 'Away']);
        $events->record('member.joined', $studio, [], $gone->id);
        $studio->studioUsers()->where('user_id', $gone->id)->delete(); // removed since: named, not linked
        $events->record('session.cancelled', $studio, ['title' => 'Silks']); // no person: not listed

        $html = $this->actingAs($admin)->get($this->page($studio))->assertOk()
            ->assertSeeInOrder(['Next 7 days', $tomorrow->format('D, M j'), '2', '2 / 12', '1 full', '1', $tomorrow->copy()->addDays(2)->format('D, M j'), '1 cancelled'], false)
            ->assertSee("/{$studio->slug}/admin/sessions?from=".$tomorrow->toDateString(), false)
            ->assertSeeInOrder(['Recent activity', 'Gone Away', 'Joined', 'Person1 Lee', 'Joined'])
            ->assertSee("/{$studio->slug}/admin/members/{$members[0]->id}")
            ->getContent();
        $this->assertStringNotContainsString("/admin/members/{$gone->id}\"", $html);
    }

    public function test_new_numbers_and_last_months_sales(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'UTC')); // mid-month, so "last month" is plain
        $studio = $this->studio(['timezone' => 'UTC']);
        $admin = $this->userIn($studio, 'admin');
        $this->userIn($studio, 'member');
        $old = $this->userIn($studio, 'member');
        $studio->studioUsers()->where('user_id', $old->id)->update(['created_at' => now()->subDays(45)]);
        $session = $this->classSession($this->program($studio), ['starts_at' => now()->subDays(2)]);
        Booking::create(['studio_id' => $studio->id, 'class_session_id' => $session->id, 'user_id' => $old->id, 'attendee_id' => $this->attendee($studio, $old)->id,
            'status' => 'attended', 'booked_at' => now()->subDays(3), 'attended_at' => now()->subDays(2)]);
        $sale = fn (int $cents, $when, int $n) => Order::create(['studio_id' => $studio->id, 'number' => $n, 'channel' => 'online', 'method' => 'stripe', 'status' => 'paid',
            'currency' => 'usd', 'subtotal_cents' => $cents, 'total_cents' => $cents, 'paid_at' => $when]);

        $this->actingAs($admin)->get($this->page($studio))->assertOk()
            ->assertSee('<strong>1</strong><span>New members, last 30 days</span>', false)
            ->assertSee('<strong>1</strong><span>Checked in, last 7 days</span>', false)
            ->assertDontSee('by this time last month');

        $sale(5000, now(), 1001);
        $sale(3000, now()->subMonthNoOverflow()->subMinute(), 1002); // last month, before now
        $sale(9000, now()->subMonthNoOverflow()->addHour(), 1003); // last month, after this time of day
        $this->get($this->page($studio))->assertSee('$50.00')->assertSee('$30.00 by this time last month');
    }
}
