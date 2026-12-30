<?php

namespace App\Services;

use App\Models\Studio;
use App\Models\StudioUser;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * The guided tour (decision 55): a first-run walk through the admin for a studio's staff.
 *
 * Each step points at the page where the work is done, and the admin layout shows a bar there saying
 * what to do. Steps Loft can see for itself (a season exists, Stripe is connected…) tick themselves,
 * for everyone at the studio; the rest count once the person presses Next step. Where each person is,
 * and what they skipped, is kept on their studio_users row, so it's per person per studio.
 */
class Tutorial
{
    /** Every step, in order. Instructors get only the ones for all staff. */
    public const STEPS = ['studio', 'season', 'classes', 'stripe', 'plans', 'waiver', 'import', 'booking', 'checkin', 'door', 'team'];

    public const DONE = 'done';

    public const SKIPPED = 'skipped';

    public const TODO = 'todo';

    /**
     * Each step: who it's for ('admin', or 'staff' for everyone), its title, a line for the guide, the
     * page where it's done, the pages that count as "there" (route patterns), what to do there, and
     * how Loft can tell it's done (null: the person says so).
     *
     * @return array<string, array{for: string, optional: bool, title: string, summary: string, page: string, route: string, pages: list<string>, hint: string, check: ?Closure}>
     */
    private function definitions(Studio $studio): array
    {
        return [
            'studio' => [
                'for' => 'admin', 'optional' => false,
                'title' => 'Your studio’s details',
                'summary' => 'Your logo, brand color, time zone and booking policies.',
                'page' => 'Settings', 'route' => 'studio.admin.settings', 'pages' => ['studio.admin.settings*'],
                'hint' => 'Upload your logo, choose your brand color, and check the time zone, currency and reply-to email. The booking policies start at defaults that suit most studios. Press Save settings when you’re done.',
                'check' => null,
            ],
            'season' => [
                'for' => 'admin', 'optional' => false,
                'title' => 'Add a season',
                'summary' => 'The dates your weekly classes run, such as September to May.',
                'page' => 'Seasons', 'route' => 'studio.admin.seasons.index', 'pages' => ['studio.admin.seasons.*'],
                'hint' => 'Under Add a season, give it a name and its first and last day, then press Add season. Open all year? Make one long season. Weekly classes repeat across it.',
                'check' => fn () => $studio->seasons()->exists(),
            ],
            'classes' => [
                'for' => 'admin', 'optional' => false,
                'title' => 'Add your classes',
                'summary' => 'Each weekly class or one-off event, with its day, time and size.',
                'page' => 'Programs', 'route' => 'studio.admin.programs.index', 'pages' => ['studio.admin.programs.*', 'studio.admin.rooms.*'],
                'hint' => 'Press Add a program. Choose a weekly class or a one-off event, its day and time, how many people fit, the instructor and the drop-in price, and tick Published. Creating it puts its classes on your schedule for the season.',
                'check' => fn () => $studio->programs()->exists(),
            ],
            'stripe' => [
                'for' => 'admin', 'optional' => false,
                'title' => 'Connect Stripe',
                'summary' => 'So members can pay you online. The money goes straight to your own Stripe account.',
                'page' => 'Payments', 'route' => 'studio.admin.payments', 'pages' => ['studio.admin.payments*'],
                'hint' => 'Press Connect Stripe. Stripe asks for your business details and the bank account for your payouts, then sends you back here. You’re done when this page says Stripe is connected.',
                'check' => fn () => $studio->stripeReady(),
            ],
            'plans' => [
                'for' => 'admin', 'optional' => false,
                'title' => 'Create your plans',
                'summary' => 'Memberships, class packs, seasonal tuition and drop-ins, ready to buy online.',
                'page' => 'Plans & pricing', 'route' => 'studio.admin.plans.index', 'pages' => ['studio.admin.plans.*'],
                'hint' => 'Press Add a plan, pick the kind, set the price and what it covers, and save. Once Stripe is connected, press Create in Stripe on each plan so members can buy it online.',
                'check' => fn () => $studio->plans()->exists() && ! $studio->plans()->where('active', true)->whereNull('stripe_price_id')->exists(),
            ],
            'waiver' => [
                'for' => 'admin', 'optional' => false,
                'title' => 'Publish your waiver',
                'summary' => 'Members sign it before their first class, and staff see who has at the door.',
                'page' => 'Waivers', 'route' => 'studio.admin.waivers.index', 'pages' => ['studio.admin.waivers.*'],
                'hint' => 'Press New waiver, paste your waiver text, choose whether every class needs it or only some, leave In force ticked and save.',
                'check' => fn () => $studio->activeWaivers()->isNotEmpty(),
            ],
            'import' => [
                'for' => 'admin', 'optional' => true,
                'title' => 'Bring your members over',
                'summary' => 'Moving from another system? Import members, families, credits and memberships.',
                'page' => 'Import', 'route' => 'studio.admin.imports.index', 'pages' => ['studio.admin.imports.*'],
                'hint' => 'Upload your old system’s export of members first, then their credits and memberships. Loft matches the columns and shows a preview before anything is added, and you can undo an import for 30 days.',
                'check' => fn () => $studio->imports()->where('status', 'done')->exists(),
            ],
            'booking' => [
                'for' => 'admin', 'optional' => false,
                'title' => 'How booking works',
                'summary' => 'Share your schedule link: members join, sign, pay and book from it. You can book people in too.',
                'page' => 'Sessions', 'route' => 'studio.admin.sessions.index', 'pages' => ['studio.admin.sessions.*'],
                'hint' => 'Every class is listed here by date. Press Roster on one to see who’s coming, add someone (tick Comp to let them in free), move them to another apparatus, or cancel the class.',
                'check' => null,
            ],
            'checkin' => [
                'for' => 'staff', 'optional' => false,
                'title' => 'Check people in',
                'summary' => 'Mark who came to each class, from a phone or tablet at the door.',
                'page' => 'Check-in', 'route' => 'studio.admin.checkin', 'pages' => ['studio.admin.checkin*'],
                'hint' => 'Pick a class, then press Here as each person arrives, or No-show for anyone who didn’t come. The arrows at the top show another day.',
                'check' => null,
            ],
            'door' => [
                'for' => 'staff', 'optional' => false,
                'title' => 'At the door: waivers and notes',
                'summary' => 'What the roster tells you about each person before class starts.',
                'page' => 'Check-in', 'route' => 'studio.admin.checkin', 'pages' => ['studio.admin.checkin*'],
                'hint' => 'Look beside each name: No waiver means they haven’t signed yet, ⚠ shows injury notes, and the photo answer says whether they can be in photos. Without a waiver, ask them to sign on their phone, or give a reason and press Check in anyway.',
                'check' => null,
            ],
            'team' => [
                'for' => 'admin', 'optional' => true,
                'title' => 'Invite your team',
                'summary' => 'Add your instructors and front-desk staff. Each gets their own login and a short tour.',
                'page' => 'Staff', 'route' => 'studio.admin.staff.index', 'pages' => ['studio.admin.staff.*'],
                'hint' => 'Under Add staff, enter their email (and name, if they’re new to Loft) and choose Instructor (check-in only) or Admin (everything), then press Add. New people get an email with a link to choose a password, which works for 7 days; Resend invite sends a fresh one.',
                'check' => fn () => $studio->studioUsers()->whereIn('role', StudioUser::STAFF_ROLES)->count() > 1,
            ],
        ];
    }

    /**
     * Where this person is in the tour: each of their steps with its status (done, skipped or todo),
     * the step they're on, and how many are done.
     *
     * @return array{steps: array<string, array<string, mixed>>, current: array<string, mixed>, done: int, total: int, started: bool, active: bool, dismissed: bool, finished: bool}
     */
    public function progress(Studio $studio, StudioUser $member): array
    {
        $recorded = (array) ($member->tutorial_steps ?? []);
        $steps = [];
        foreach ($this->stepsFor($studio, $member) as $key => $step) {
            $mine = in_array($recorded[$key] ?? null, [self::DONE, self::SKIPPED], true) ? $recorded[$key] : null;
            $check = $step['check'];
            // What Loft can see wins: a step it can check is done only when it's really done, and moving
            // past it before then counts as skipping it for now.
            $status = $check !== null
                ? ($check() ? self::DONE : ($mine !== null ? self::SKIPPED : self::TODO))
                : ($mine ?? self::TODO);

            $steps[$key] = Arr::except($step, ['check', 'route']) + [
                'key' => $key,
                'number' => count($steps) + 1,
                'url' => route($step['route'], ['studio' => $studio]),
                'checked' => $check !== null,
                'status' => $status,
            ];
        }

        $keys = array_keys($steps);
        foreach ($keys as $i => $key) {
            $steps[$key]['previous'] = $keys[$i - 1] ?? null;
            $steps[$key]['next'] = $keys[$i + 1] ?? null;
        }

        $current = $steps[$member->tutorial_step] ?? null;
        if ($current === null) {
            $todo = array_filter($steps, fn (array $s) => $s['status'] === self::TODO);
            $current = $todo ? reset($todo) : $steps[$keys[0]];
        }

        return [
            'steps' => $steps,
            'current' => $current,
            'done' => count(array_filter($steps, fn (array $s) => $s['status'] === self::DONE)),
            'total' => count($steps),
            'started' => $member->tutorial_started_at !== null,
            'active' => $this->isActive($member),
            'dismissed' => $member->tutorial_dismissed_at !== null,
            'finished' => $member->tutorial_finished_at !== null,
        ];
    }

    /** Started, and neither hidden nor finished: the bar shows on admin pages. */
    public function isActive(StudioUser $member): bool
    {
        return $member->tutorial_started_at !== null && $member->tutorial_dismissed_at === null && $member->tutorial_finished_at === null;
    }

    /** Staff who have never started, hidden or finished it are offered it once, on their first page. Not in demo studios. */
    public function offers(Studio $studio, StudioUser $member): bool
    {
        return $member->isStaff() && ! $studio->isDemo()
            && $member->tutorial_started_at === null && $member->tutorial_dismissed_at === null && $member->tutorial_finished_at === null;
    }

    /** Whether this person's tour has the step: instructors get only the steps for all staff. */
    public function has(Studio $studio, StudioUser $member, string $key): bool
    {
        return array_key_exists($key, $this->stepsFor($studio, $member));
    }

    /**
     * What the admin layout shows on a page: the first-run offer (only on the person's first page:
     * the dashboard for admins, check-in for instructors), the bar for the step they're on, or nothing.
     * The tour's own pages and the subscription pages never show either.
     *
     * @return array{mode: string, total?: int, tour?: array, step?: array, here?: bool}|null
     */
    public function banner(Studio $studio, StudioUser $member, ?string $route): ?array
    {
        if ($route === null || Str::is(['studio.admin.tutorial*', 'studio.admin.subscription*'], $route)) {
            return null;
        }
        if ($this->offers($studio, $member)) {
            $home = $member->atLeast('admin') ? 'studio.admin.dashboard' : 'studio.admin.checkin';

            return $route === $home ? ['mode' => 'offer', 'total' => count($this->stepsFor($studio, $member))] : null;
        }
        if (! $this->isActive($member)) {
            return null;
        }
        $tour = $this->progress($studio, $member);

        return ['mode' => 'active', 'tour' => $tour, 'step' => $tour['current'], 'here' => Str::is($tour['current']['pages'], $route)];
    }

    /**
     * Start the tour, or pick it up where they left it (or at the step given, one of theirs); once
     * finished, it starts again. Returns the step to show.
     */
    public function start(Studio $studio, StudioUser $member, ?string $at = null): string
    {
        if ($member->tutorial_finished_at !== null) {
            $this->restart($studio, $member);
        }
        $member->fill(['tutorial_started_at' => $member->tutorial_started_at ?? now(), 'tutorial_dismissed_at' => null]);
        $step = $at ?? $this->progress($studio, $member)['current']['key'];
        $member->fill(['tutorial_step' => $step])->save();

        return $step;
    }

    /** Forget what they did and start from the first step. Steps Loft can see stay done. */
    public function restart(Studio $studio, StudioUser $member): string
    {
        $step = array_key_first($this->stepsFor($studio, $member));
        $member->fill([
            'tutorial_step' => $step,
            'tutorial_steps' => null,
            'tutorial_started_at' => now(),
            'tutorial_dismissed_at' => null,
            'tutorial_finished_at' => null,
        ])->save();

        return $step;
    }

    /**
     * Move past a step: Next step marks it done (or, for a step Loft can check, skipped until it's really
     * done), Skip marks it skipped. Moving past the last step finishes the tour. Returns the next step,
     * or null when the tour is finished.
     */
    public function advance(Studio $studio, StudioUser $member, string $key, bool $skip = false): ?string
    {
        $keys = array_keys($this->stepsFor($studio, $member));
        $next = $keys[array_search($key, $keys, true) + 1] ?? null;
        $recorded = (array) ($member->tutorial_steps ?? []);
        $recorded[$key] = $skip ? self::SKIPPED : self::DONE;

        $member->fill([
            'tutorial_steps' => $recorded,
            'tutorial_step' => $next,
            'tutorial_started_at' => $member->tutorial_started_at ?? now(),
            'tutorial_dismissed_at' => null,
            'tutorial_finished_at' => $next === null ? now() : $member->tutorial_finished_at,
        ])->save();

        return $next;
    }

    /** "Not now" or "Hide the tour": no offer and no bar until they start it again. Progress is kept. */
    public function dismiss(StudioUser $member): void
    {
        $member->fill(['tutorial_dismissed_at' => now()])->save();
    }

    /** Opening a step's page while the tour is on makes it the step they're on, so the bar follows them. */
    public function visit(StudioUser $member, string $key): void
    {
        if ($this->isActive($member) && $member->tutorial_step !== $key) {
            $member->fill(['tutorial_step' => $key])->save();
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function stepsFor(Studio $studio, StudioUser $member): array
    {
        $admin = $member->atLeast('admin');

        return array_filter($this->definitions($studio), fn (array $step) => $admin || $step['for'] === 'staff');
    }
}
