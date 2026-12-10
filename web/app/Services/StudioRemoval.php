<?php

namespace App\Services;

use App\Mail\StudioMessage;
use App\Models\AccessCredential;
use App\Models\Attendee;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Entitlement;
use App\Models\MemberRiskScore;
use App\Models\MemberSnapshot;
use App\Models\SeriesEnrollment;
use App\Models\Studio;
use App\Models\StudioUser;
use App\Models\User;
use App\Models\WeeklyBooking;
use App\Services\Stripe\StripeClient;
use App\Services\Stripe\StripeException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Staff take a member out of their studio (decision 51). Only this studio: the person's Loft account
 * stays, since they may belong to other studios, and they could join again.
 *
 * - Renewing memberships are cancelled in Stripe first, so nobody is charged after they've gone; if
 *   Stripe refuses, nothing changes.
 * - Series they're signed up for are withdrawn; their other classes still to come are cancelled,
 *   without an email each, and waitlists move up.
 * - Their other plans end, their family members leave the studio's lists (archived, as when a member
 *   removes someone), and their tags and fobs stop working.
 * - Their membership row goes, with the consents on it, and their activity scores.
 * - Kept, as the studio's records: sales and payments, signed waivers, the delivery log and history.
 *
 * One email tells them, if anything they'd booked or paid for was cancelled.
 */
class StudioRemoval
{
    public function __construct(
        private readonly StripeClient $stripe,
        private readonly Bookings $bookings,
        private readonly SeriesSignups $series,
        private readonly DomainEvents $events,
        private readonly Messages $messages,
    ) {}

    /**
     * What removing them would do, for the page that asks.
     *
     * @return array{bookings: int, renewing: list<string>, plans: list<string>, series: list<string>, people: int, tags: int}
     */
    public function preview(Studio $studio, User $member): array
    {
        $entitlements = $this->activeEntitlements($studio, $member);
        [$renewing, $other] = $entitlements->partition(fn (Entitlement $e) => $e->stripe_subscription_id !== null);

        return [
            'bookings' => $this->upcomingBookings($studio, $member)->count(),
            'renewing' => $renewing->map(fn (Entitlement $e) => $e->plan?->name ?? 'Membership')->values()->all(),
            'plans' => $other->map(fn (Entitlement $e) => $e->plan?->name ?? 'A plan')->values()->all(),
            'series' => $this->activeEnrollments($studio, $member)->map(fn (SeriesEnrollment $e) => $e->series?->name ?? 'A series')->unique()->values()->all(),
            'people' => Attendee::where('studio_id', $studio->id)->where('user_id', $member->id)->where('status', 'active')->count(),
            'tags' => $this->tags($studio, $member)->count(),
        ];
    }

    /**
     * Take $member out of $studio. Returns what was done (as preview()).
     *
     * @throws InvalidArgumentException when they're staff (removed on the Staff page) or not a member here
     * @throws StripeException when a renewing membership can't be cancelled; nothing changes then
     */
    public function remove(Studio $studio, User $member, User $by): array
    {
        $membership = StudioUser::where('studio_id', $studio->id)->where('user_id', $member->id)->first();
        if (! $membership) {
            throw new InvalidArgumentException("{$member->name} isn’t a member of {$studio->name}.");
        }
        if ($membership->role !== 'member') {
            throw new InvalidArgumentException('Staff are removed on the Staff page.');
        }
        $done = $this->preview($studio, $member);

        // Stop billing before anything else, as account deletion does.
        foreach ($this->activeEntitlements($studio, $member)->whereNotNull('stripe_subscription_id') as $entitlement) {
            if ($studio->stripe_account_id) {
                $this->stripe->cancelSubscription($studio, $entitlement->stripe_subscription_id);
            }
            $entitlement->update(['status' => 'cancelled', 'expires_at' => now()]);
        }

        // Series first: their own withdrawal cancels the series' classes and make-up credits.
        foreach ($this->activeEnrollments($studio, $member) as $enrollment) {
            $this->series->withdraw($enrollment, 'removed', notify: false);
        }

        $freed = DB::transaction(function () use ($studio, $member, $membership, $by, $done) {
            $freed = collect(); // classes where they held a seat, for the waitlist
            foreach ($this->upcomingBookings($studio, $member)->get() as $booking) {
                $from = $booking->status;
                if ($from === 'booked') {
                    $freed->push($booking->class_session_id);
                }
                $booking->update(['status' => 'cancelled', 'cancelled_at' => now(), 'position' => null]);
                $this->events->forBooking('booking.cancelled', $booking, ['by' => 'staff', 'late' => false, 'from' => $from, 'credit_refunded' => false, 'removed' => true]);
            }
            $this->activeEntitlements($studio, $member)->each(fn (Entitlement $e) => $e->update(['status' => 'cancelled', 'expires_at' => now()]));
            Attendee::where('studio_id', $studio->id)->where('user_id', $member->id)->where('status', 'active')->update(['status' => 'archived']);
            $this->tags($studio, $member)->update(['revoked_at' => now()]);
            $studio->paymentRequests()->where('user_id', $member->id)->where('status', 'open')->update(['status' => 'cancelled', 'cancelled_at' => now()]); // their Pay now links stop working
            WeeklyBooking::active()->where('studio_id', $studio->id)->where('user_id', $member->id)->update(['stopped_at' => now(), 'stopped_reason' => 'removed']);
            MemberSnapshot::where('studio_id', $studio->id)->where('user_id', $member->id)->delete();
            MemberRiskScore::where('studio_id', $studio->id)->where('user_id', $member->id)->delete();
            $membership->delete();
            $this->events->record('member.removed', $studio, [
                'by' => $by->id,
                'classes_cancelled' => $done['bookings'],
                'plans_ended' => count($done['renewing']) + count($done['plans']),
                'series_withdrawn' => count($done['series']),
            ], $member->id);

            return $freed->unique();
        });

        ClassSession::whereIn('id', $freed)->get()->each(fn (ClassSession $s) => rescue(fn () => $this->bookings->promoteWaitlist($s)));
        $member->forgetMemberships();
        $this->tell($studio, $member, $done);
        Log::info('Member removed from studio', ['studio_id' => $studio->id, 'user_id' => $member->id, 'by' => $by->id]);

        return $done;
    }

    /** One email, if anything they'd booked or paid for was cancelled. */
    private function tell(Studio $studio, User $member, array $done): void
    {
        $plans = [...$done['renewing'], ...$done['plans']];
        if (! $done['bookings'] && ! $plans && ! $done['series']) {
            return;
        }
        $details = array_filter([
            'Classes cancelled' => $done['bookings'] ? (string) $done['bookings'] : null,
            'Plans ended' => $plans ? implode(', ', array_unique($plans)) : null,
            'Series' => $done['series'] ? implode(', ', $done['series']) : null,
        ]);
        $this->messages->email($member, new StudioMessage($studio, 'Your membership has ended',
            ["{$studio->name} has closed your membership, so your classes still to come were cancelled and your plans have ended."],
            $details,
            [($done['renewing'] ? 'Nothing will renew. ' : '').'If that’s a surprise, just reply to this email.'],
            null, null, 'removed_from_studio'), "removed_from_studio:studio:{$studio->id}:user:{$member->id}:".now()->timestamp);
    }

    /** @return Builder<Booking> booked or waitlisted, in classes still to come */
    private function upcomingBookings(Studio $studio, User $member)
    {
        return Booking::where('studio_id', $studio->id)->where('user_id', $member->id)
            ->whereIn('status', Booking::ACTIVE_STATUSES)
            ->whereHas('classSession', fn ($q) => $q->where('starts_at', '>', now()));
    }

    /** @return Collection<int, Entitlement> */
    private function activeEntitlements(Studio $studio, User $member): Collection
    {
        return Entitlement::with('plan')->where('studio_id', $studio->id)->where('user_id', $member->id)
            ->whereIn('status', ['active', 'past_due'])->whereNull('series_enrollment_id')->get();
    }

    /** @return Collection<int, SeriesEnrollment> */
    private function activeEnrollments(Studio $studio, User $member): Collection
    {
        return SeriesEnrollment::with('series')->where('studio_id', $studio->id)->where('user_id', $member->id)
            ->whereIn('status', ['pending', 'active'])->get();
    }

    /** @return Builder<AccessCredential> */
    private function tags(Studio $studio, User $member)
    {
        return AccessCredential::where('studio_id', $studio->id)->whereNull('revoked_at')
            ->whereIn('attendee_id', Attendee::where('studio_id', $studio->id)->where('user_id', $member->id)->select('id'));
    }
}
