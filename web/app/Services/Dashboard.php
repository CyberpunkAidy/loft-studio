<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\DomainEvent;
use App\Models\Entitlement;
use App\Models\PaymentRequest;
use App\Models\Studio;
use App\Models\WaiverOverride;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the admin dashboard shows beyond today's classes (decision 58): what needs the studio's
 * attention, the next seven days at a glance, and recent activity.
 */
class Dashboard
{
    /** How many names each attention list shows before "and N more". */
    public const SHOW = 5;

    public function __construct(private readonly Waivers $waivers) {}

    /**
     * Things someone at the studio should act on. Only lists with something in them are returned.
     *
     * @return list<array{key: string, title: string, hint: string, count: int, rows: list<array{label: string, detail: string, url: string}>, more: ?string}>
     */
    public function attention(Studio $studio): array
    {
        return array_values(array_filter([
            $this->pastDue($studio),
            $this->endingSoon($studio),
            $this->unsignedWaivers($studio),
            $this->waitingToPay($studio),
        ], fn (?array $list) => $list && $list['count'] > 0));
    }

    /**
     * The next seven days after today, a row a day: classes, seats booked and offered, waitlist, full classes.
     *
     * @return Collection<int, array{date: Carbon, classes: int, booked: int, capacity: int, waitlist: int, full: int, cancelled: int, url: string}>
     */
    public function week(Studio $studio): Collection
    {
        $from = $studio->localNow()->startOfDay()->addDay();
        $to = $from->copy()->addDays(7);
        $sessions = $studio->sessions()->withSeatCounts()
            ->where('starts_at', '>=', $from->copy()->utc())->where('starts_at', '<', $to->copy()->utc())
            ->orderBy('starts_at')->get();
        $byDay = $sessions->groupBy(fn (ClassSession $s) => $studio->local($s->starts_at)->toDateString());

        return collect(range(0, 6))->map(function (int $i) use ($from, $byDay) {
            $date = $from->copy()->addDays($i);
            /** @var Collection<int, ClassSession> $day */
            $day = $byDay->get($date->toDateString(), collect());
            $running = $day->reject(fn (ClassSession $s) => $s->isCancelled());

            return [
                'date' => $date,
                'classes' => $running->count(),
                'booked' => $running->sum(fn (ClassSession $s) => $s->bookedCount()),
                'capacity' => $running->sum(fn (ClassSession $s) => (int) $s->capacity),
                'waitlist' => $running->sum(fn (ClassSession $s) => $s->waitlistCount()),
                'full' => $running->filter(fn (ClassSession $s) => $s->capacity > 0 && $s->bookedCount() >= $s->capacity)->count(),
                'cancelled' => $day->count() - $running->count(),
                'url' => route('studio.admin.sessions.index', ['from' => $date->toDateString()]),
            ];
        });
    }

    /**
     * The latest things that happened at the studio, from the activity history.
     *
     * @return Collection<int, array{who: string, what: string, when: Carbon, url: ?string}>
     */
    public function activity(Studio $studio, int $limit = 12): Collection
    {
        $members = $studio->studioUsers()->pluck('user_id')->flip();

        return DomainEvent::with('user', 'attendee')->where('studio_id', $studio->id)
            ->whereNotNull('user_id')
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (DomainEvent $e) => [
                'who' => $e->attendee?->name ?? $e->user?->name ?? 'Someone',
                'what' => $e->label(),
                'when' => $studio->local($e->occurred_at ?? $e->created_at),
                'url' => $e->user_id && $members->has($e->user_id) ? route('studio.admin.members.show', ['member' => $e->user_id]) : null,
            ]);
    }

    /** Renewing memberships whose last payment failed. */
    private function pastDue(Studio $studio): array
    {
        $list = $studio->entitlements()->where('status', 'past_due')->with('user', 'plan')->orderBy('updated_at')->get()
            ->filter(fn (Entitlement $e) => $e->user);

        return $this->list('past_due', 'Payments that failed',
            'Their card was declined. Stripe tries again and has emailed them; you may want to reach out.',
            $list->map(fn (Entitlement $e) => [
                'label' => $e->user->name,
                'detail' => $e->plan?->name ?? 'Membership',
                'url' => route('studio.admin.members.show', ['member' => $e->user_id]),
            ]));
    }

    /**
     * Monthly memberships nothing renews (paid in person, comped with an end date, or brought over) that
     * end in the next seven days, unless the member already has the next one.
     */
    private function endingSoon(Studio $studio): array
    {
        $ending = $studio->entitlements()->where('kind', 'subscription')->where('status', 'active')
            ->whereNull('stripe_subscription_id')->whereNull('series_enrollment_id')
            ->whereBetween('expires_at', [now(), now()->addDays(7)])
            ->with('user', 'plan')->orderBy('expires_at')->get()
            ->filter(fn (Entitlement $e) => $e->user);
        if ($ending->isEmpty()) {
            return $this->list('ending', '', '', collect());
        }
        $next = $studio->entitlements()->where('kind', 'subscription')->whereIn('status', ['active', 'past_due'])
            ->whereIn('user_id', $ending->pluck('user_id'))->get();
        $ending = $ending->reject(fn (Entitlement $e) => $next->contains(fn (Entitlement $n) => $n->id !== $e->id && $n->user_id === $e->user_id
            && ($n->stripe_subscription_id || $n->expires_at === null || $n->expires_at->gt($e->expires_at))));

        return $this->list('ending', 'Memberships ending this week',
            'Paid in person or brought over, so nothing renews them. Record the next month with Add a plan, or send it to pay.',
            $ending->map(fn (Entitlement $e) => [
                'label' => $e->user->name,
                'detail' => ($e->plan?->name ?? 'Membership').' · ends '.$studio->local($e->expires_at)->format('D, M j'),
                'url' => route('studio.admin.members.show', ['member' => $e->user_id]),
            ]));
    }

    /** People booked into a class in the next seven days who still have a waiver to sign. */
    private function unsignedWaivers(Studio $studio): array
    {
        if ($studio->activeWaivers()->isEmpty()) {
            return $this->list('waivers', '', '', collect());
        }
        $bookings = $studio->bookings()->where('status', 'booked')
            ->whereHas('classSession', fn ($q) => $q->where('status', 'scheduled')->where('starts_at', '>', now())->where('starts_at', '<', now()->addDays(7)))
            ->with('attendee', 'classSession.program')->get()
            ->filter(fn (Booking $b) => $b->attendee && $b->classSession?->program)
            ->sortBy(fn (Booking $b) => $b->classSession->starts_at);
        $overridden = WaiverOverride::whereIn('booking_id', $bookings->pluck('id'))->pluck('booking_id')->flip();
        $signed = [];
        $missing = $bookings->reject(function (Booking $b) use ($studio, $overridden, &$signed) {
            if ($overridden->has($b->id)) {
                return true;
            }
            $key = $b->attendee_id.':'.$b->classSession->program_id;

            return $signed[$key] ??= $this->waivers->isSigned($studio, $b->attendee, $b->classSession->program);
        });

        return $this->list('waivers', 'Booked without a signed waiver',
            'They’re asked to sign before they can be checked in. A reminder from you can help.',
            $missing->map(fn (Booking $b) => [
                'label' => $b->attendee->name,
                'detail' => $b->classSession->program->title.' · '.$studio->local($b->classSession->starts_at)->format('D g:i A'),
                'url' => route('studio.admin.sessions.show', ['session' => $b->class_session_id]),
            ]));
    }

    /** Plans staff sent to pay that are still open. */
    private function waitingToPay(Studio $studio): array
    {
        $open = PaymentRequest::open()->where('studio_id', $studio->id)->with('user', 'plan')->orderBy('created_at')->get()
            ->filter(fn (PaymentRequest $r) => $r->user);

        return $this->list('requests', 'Waiting for them to pay',
            'Plans you sent with a Pay now link. Links stop working after '.PaymentRequest::DAYS.' days.',
            $open->map(fn (PaymentRequest $r) => [
                'label' => $r->user->name,
                'detail' => ($r->plan?->name ?? 'Plan').' · sent '.$studio->local($r->created_at)->format('M j'),
                'url' => route('studio.admin.members.show', ['member' => $r->user_id]).'#send-plan',
            ]));
    }

    /** @param  Collection<int, array{label: string, detail: string, url: string}>  $rows */
    private function list(string $key, string $title, string $hint, Collection $rows): array
    {
        $count = $rows->count();

        return [
            'key' => $key,
            'title' => $title,
            'hint' => $hint,
            'count' => $count,
            'rows' => $rows->take(self::SHOW)->values()->all(),
            'more' => $count > self::SHOW ? 'and '.($count - self::SHOW).' more' : null,
        ];
    }
}
