<?php

namespace App\Services;

use App\Mail\StudioMessage;
use App\Models\Attendee;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Entitlement;
use App\Models\Program;
use App\Models\Studio;
use App\Models\User;
use App\Models\WeeklyBooking;
use App\Support\BookingException;
use Illuminate\Support\Collection;

/**
 * Book every week (decision 54). A member with a monthly membership can have someone booked into the
 * same weekly class each week. Loft books the next few weeks (WEEKS, or less if the studio opens
 * booking later) and tops up hourly. A week is booked only when a membership covers it, so nothing is
 * booked while there's no membership, past the date an in-person month runs to, or beyond the weekly
 * limit, and it carries on once there is one. Packs are never spent. A week the member cancelled
 * isn't booked again. Each week is booked like any member booking, as source "weekly", without
 * an email each; the member gets one email when it starts, and the usual waitlist emails.
 */
class WeeklyBookings
{
    public const WEEKS = 4;

    public function __construct(
        private readonly Bookings $bookings,
        private readonly Entitlements $entitlements,
        private readonly DomainEvents $events,
        private readonly Messages $messages,
    ) {}

    /** Can this program be booked every week (a weekly class, not an event)? */
    public static function isWeekly(Program $program): bool
    {
        return ! $program->isEvent() && $program->weekday !== null && $program->is_published;
    }

    /** A monthly membership of this account's that covers the program, if any (whatever this week's limit). */
    public function membership(Studio $studio, int $userId, Program $program): ?Entitlement
    {
        return $studio->entitlements()->where('user_id', $userId)->where('kind', 'subscription')
            ->whereIn('status', ['active', 'past_due'])->whereNull('series_enrollment_id')
            ->get()->first(fn (Entitlement $e) => ! $e->isExpired() && $e->covers($program));
    }

    /** The person's weekly booking for this class, if it's on. */
    public function activeFor(Attendee $attendee, Program $program): ?WeeklyBooking
    {
        return WeeklyBooking::active()->where('attendee_id', $attendee->id)->where('program_id', $program->id)->first();
    }

    /**
     * Turn it on and book the weeks ahead. $first is the booking just made, whose apparatus and online
     * spot it keeps. One email lists what was booked.
     *
     * @return array{weekly: WeeklyBooking, booked: Collection<int, Booking>}
     *
     * @throws BookingException when the class isn't weekly or no membership covers it
     */
    public function start(Attendee $attendee, Program $program, User $member, ?Booking $first = null): array
    {
        $studio = $program->studio;
        if ((int) $attendee->user_id !== (int) $member->id || (int) $attendee->studio_id !== (int) $studio->id || $attendee->status !== 'active') {
            throw new BookingException('forbidden', 'That attendee is not on your account.');
        }
        if (! self::isWeekly($program)) {
            throw new BookingException('weekly', 'Only weekly classes can be booked every week.');
        }
        if (! $this->membership($studio, $member->id, $program)) {
            throw new BookingException('weekly', 'Booking every week needs a monthly membership that covers this class.');
        }
        if ($existing = $this->activeFor($attendee, $program)) {
            return ['weekly' => $existing, 'booked' => $this->fill($existing)];
        }

        $weekly = WeeklyBooking::create([
            'studio_id' => $studio->id,
            'program_id' => $program->id,
            'attendee_id' => $attendee->id,
            'user_id' => $member->id,
            'apparatus_id' => $first?->status === 'booked' ? $first->apparatus_id : null,
            'online' => (bool) $first?->online_spot,
        ]);
        $weekly->setRelation('program', $program)->setRelation('attendee', $attendee)->setRelation('studio', $studio);
        $booked = $this->fill($weekly);
        $this->events->record('weekly.started', $studio, ['weekly_booking_id' => $weekly->id, 'program_id' => $program->id, 'program_title' => $program->title], $member->id, $attendee->id);
        $this->tell($weekly, $member, $booked, $first);

        return ['weekly' => $weekly, 'booked' => $booked];
    }

    /**
     * Book the weeks ahead that aren't booked yet. Weeks with no covering membership, a week the
     * member cancelled, series-only classes, and anything the booking rules refuse are skipped.
     *
     * @return Collection<int, Booking> the bookings made
     */
    public function fill(WeeklyBooking $weekly): Collection
    {
        $made = collect();
        $weekly->loadMissing('program', 'attendee', 'studio');
        $program = $weekly->program;
        $attendee = $weekly->attendee;
        $studio = $weekly->studio;
        if (! $weekly->isActive() || ! $program || ! $attendee || $attendee->status !== 'active' || ! self::isWeekly($program) || $studio->isPaused()) {
            return $made;
        }
        $days = self::WEEKS * 7;
        $opens = (int) $studio->setting('booking_opens_days_before');
        if ($opens > 0) {
            $days = min($days, $opens);
        }
        $sessions = $program->sessions()->where('status', 'scheduled')
            ->where('starts_at', '>', now())->where('starts_at', '<=', now()->addDays($days))
            ->orderBy('starts_at')->get();
        foreach ($sessions as $session) {
            $session->setRelation('studio', $studio)->setRelation('program', $program);
            if (Booking::where('class_session_id', $session->id)->where('attendee_id', $attendee->id)->exists()) {
                continue; // booked already, or a week they cancelled
            }
            if ($this->bookings->seriesOnly($session)) {
                continue;
            }
            $membership = $this->coveringMembership($studio, (int) $weekly->user_id, $session);
            if (! $membership) {
                continue;
            }
            $apparatus = $weekly->apparatus_id && ($slot = $session->apparatusSlots()->get($weekly->apparatus_id)) && ! $slot->isFull() ? $weekly->apparatus_id : null;
            try {
                $made->push($this->bookings->book($session, $attendee, (int) $weekly->user_id, 'weekly', $membership, apparatusId: $apparatus, online: $weekly->online));
            } catch (BookingException) {
                // A new waiver to sign, an age limit, the class and its waitlist full, booking closed: that week is skipped.
            }
        }

        return $made;
    }

    /** Hourly: top up every weekly booking that's on. */
    public function fillAll(): int
    {
        $count = 0;
        WeeklyBooking::active()->with('program', 'attendee', 'studio')->chunkById(200, function ($weekly) use (&$count) {
            foreach ($weekly as $w) {
                $count += rescue(fn () => $this->fill($w)->count(), 0);
            }
        });

        return $count;
    }

    /** Stop booking every week. Classes already booked stay booked. */
    public function stop(WeeklyBooking $weekly, string $reason, ?User $by = null): void
    {
        if (! $weekly->isActive()) {
            return;
        }
        $weekly->update(['stopped_at' => now(), 'stopped_reason' => $reason]);
        $this->events->record('weekly.stopped', $weekly->studio_id, [
            'weekly_booking_id' => $weekly->id, 'program_id' => $weekly->program_id, 'program_title' => $weekly->program?->title, 'reason' => $reason, 'by' => $by?->id,
        ], $weekly->user_id, $weekly->attendee_id);
    }

    /** A membership that can pay for this session and still runs when it starts. Never credits. */
    private function coveringMembership(Studio $studio, int $userId, ClassSession $session): ?Entitlement
    {
        return $studio->entitlements()->where('user_id', $userId)->where('kind', 'subscription')->where('status', 'active')
            ->whereNull('series_enrollment_id')->orderBy('id')->get()
            ->first(fn (Entitlement $e) => ($e->expires_at === null || $session->starts_at->lt($e->expires_at)) && $this->entitlements->isUsable($e, $session));
    }

    /** @param  Collection<int, Booking>  $booked */
    private function tell(WeeklyBooking $weekly, User $member, Collection $booked, ?Booking $first): void
    {
        $studio = $weekly->studio;
        $dates = collect([$first, ...$booked])->filter()
            ->sortBy(fn (Booking $b) => $b->classSession->starts_at)
            ->map(fn (Booking $b) => $studio->local($b->classSession->starts_at)->format('M j').($b->status === 'waitlisted' ? ' (waitlist)' : ''))
            ->unique()->values()->all();
        $name = $weekly->attendee->first_name;
        $this->messages->email($member, new StudioMessage(
            $studio,
            "{$name} is booked every week",
            ["{$name} is booked into {$weekly->program->title} every week. We book a few weeks ahead while your membership covers it."],
            array_filter([
                'Class' => $weekly->program->title,
                'When' => $weekly->whenLabel(),
                'Booked so far' => $dates ? implode(', ', $dates) : null,
            ]),
            ['Can’t make a week? Cancel just that class from your account. To stop booking every week, use Stop on your account page.'],
            route('studio.account', $studio),
            'View your classes',
            'weekly_started',
        ), "weekly_started:{$weekly->id}");
    }
}
