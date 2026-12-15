<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Studio;
use App\Models\StudioUser;
use App\Services\Tutorial;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The guided tour (decision 55): the guide, a page per step, and moving through it. */
class TutorialController extends Controller
{
    public function __construct(private Tutorial $tutorial) {}

    public function index(Request $request, Studio $studio): View
    {
        return view('admin.tutorial.index', ['tour' => $this->tutorial->progress($studio, $this->member($request, $studio))]);
    }

    public function show(Request $request, Studio $studio, string $step): View
    {
        $member = $this->member($request, $studio);
        abort_unless($this->tutorial->has($studio, $member, $step), 404);
        $this->tutorial->visit($member, $step);
        $tour = $this->tutorial->progress($studio, $member);

        return view('admin.tutorial.step', ['tour' => $tour, 'step' => $tour['steps'][$step]]);
    }

    /** Start or resume the tour; from a step's page, at that step. */
    public function start(Request $request, Studio $studio): RedirectResponse
    {
        $member = $this->member($request, $studio);
        $at = $request->string('step')->toString();
        $step = $this->tutorial->start($studio, $member, $this->tutorial->has($studio, $member, $at) ? $at : null);

        return redirect()->route('studio.admin.tutorial.step', ['step' => $step]);
    }

    public function restart(Request $request, Studio $studio): RedirectResponse
    {
        $step = $this->tutorial->restart($studio, $this->member($request, $studio));

        return redirect()->route('studio.admin.tutorial.step', ['step' => $step]);
    }

    public function next(Request $request, Studio $studio, string $step): RedirectResponse
    {
        return $this->advance($request, $studio, $step, skip: false);
    }

    public function skip(Request $request, Studio $studio, string $step): RedirectResponse
    {
        return $this->advance($request, $studio, $step, skip: true);
    }

    public function dismiss(Request $request, Studio $studio): RedirectResponse
    {
        $member = $this->member($request, $studio);
        $this->tutorial->dismiss($member);
        $message = 'The tour is hidden. Pick it up again any time from Guided tour, at the bottom of the menu.';

        // Stay on the admin page they hid it from (rebuilt on this site, never another host's URL); from the
        // tour's own pages, or anywhere else, go to their first page.
        $previous = url()->previous();
        $path = (string) parse_url($previous, PHP_URL_PATH);
        $admin = '/'.$studio->slug.'/admin';
        if ($path === $admin || (str_starts_with($path, $admin.'/') && ! str_starts_with($path, $admin.'/tutorial'))) {
            $query = parse_url($previous, PHP_URL_QUERY);

            return redirect()->to(url($path).($query ? '?'.$query : ''))->with('status', $message);
        }

        return redirect()->route($member->atLeast('admin') ? 'studio.admin.dashboard' : 'studio.admin.checkin')->with('status', $message);
    }

    private function advance(Request $request, Studio $studio, string $step, bool $skip): RedirectResponse
    {
        $member = $this->member($request, $studio);
        abort_unless($this->tutorial->has($studio, $member, $step), 404);
        $next = $this->tutorial->advance($studio, $member, $step, $skip);

        if ($next === null) {
            return redirect()->route('studio.admin.tutorial')->with('success', 'You’ve finished the tour. It’s here under Guided tour whenever you want it again.');
        }

        return redirect()->route('studio.admin.tutorial.step', ['step' => $next]);
    }

    /** The signed-in person's role at this studio; the route's middleware has already made sure they're staff. */
    private function member(Request $request, Studio $studio): StudioUser
    {
        return $request->user()->membershipIn($studio);
    }
}
