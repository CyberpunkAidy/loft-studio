<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Studio;
use App\Models\StudioUser;
use App\Models\User;
use App\Services\StaffInvitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Who can run the studio. Instructors get check-in; admins get everything; owners can't be removed,
 * and only an owner can make someone else an owner (so the studio can change hands). Someone new
 * is emailed an invitation that lasts 7 days, and can be sent a fresh one until they sign in (decision 59).
 */
class StaffController extends Controller
{
    public function index(Studio $studio, StaffInvitations $invitations): View
    {
        return view('admin.staff', [
            'staff' => $studio->studioUsers()->with('user')->whereIn('role', StudioUser::STAFF_ROLES)->get()
                ->sortByDesc(fn ($s) => StudioUser::rank($s->role))->values(),
            'invitations' => $invitations,
            'linkDays' => StaffInvitations::LINK_DAYS,
        ]);
    }

    public function store(Request $request, Studio $studio, StaffInvitations $invitations): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'role' => ['required', Rule::in(['instructor', 'admin'])],
        ]);
        $email = strtolower($data['email']);
        $user = User::where('email', $email)->first();
        $newAccount = ! $user;
        if (! $user) {
            $request->validate(['first_name' => ['required'], 'last_name' => ['required']], [
                'first_name.required' => 'They don’t have an account yet. Add their name and we’ll email them a link to set a password.',
            ]);
            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $email,
                'password' => Str::random(40),
            ] + User::madeIn($studio));
        }

        $membership = $studio->studioUsers()->firstOrNew(['user_id' => $user->id]);
        if ($membership->exists && $membership->role === 'owner') {
            return back()->with('error', "{$user->name} is an owner already.");
        }
        $membership->role = $data['role'];
        $membership->save();
        $invited = $invitations->needed($user, $newAccount);
        if ($invited) {
            $invitations->send($studio, $membership->setRelation('user', $user), $request->user());
        }

        return back()->with('success', "{$user->name} is now ".($data['role'] === 'admin' ? 'an admin' : 'an instructor').'.'
            .($invited ? ' We emailed them a link to choose a password. It works for '.StaffInvitations::LINK_DAYS.' days.' : ' They sign in with their usual password.'));
    }

    /** A fresh invitation link, for someone who hasn't signed in yet. */
    public function resend(Request $request, Studio $studio, StudioUser $studioUser, StaffInvitations $invitations): RedirectResponse
    {
        abort_unless(in_array($studioUser->role, StudioUser::STAFF_ROLES, true), 404);
        $name = $studioUser->user->name;
        if (! $invitations->pending($studioUser)) {
            return back()->with('error', "{$name} has already signed in.");
        }
        if ($studioUser->invited_at->gt(now()->subMinute())) {
            return back()->with('error', "We just emailed {$name}. Give it a minute, and ask them to check spam and promotions.");
        }
        $invitations->send($studio, $studioUser, $request->user());

        return back()->with('success', "We emailed {$name} a new link to choose a password. It works for ".StaffInvitations::LINK_DAYS.' days.');
    }

    public function update(Request $request, Studio $studio, StudioUser $studioUser): RedirectResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(['instructor', 'admin', 'owner'])]]);
        if ($studioUser->role === 'owner') {
            return back()->with('error', 'Owners keep full access.');
        }
        if ($data['role'] === 'owner') {
            abort_unless($request->user()->hasRoleIn($studio, 'owner'), 403);
            $studioUser->update(['role' => 'owner']);

            return back()->with('success', "{$studioUser->user->name} is now an owner.");
        }
        $studioUser->update(['role' => $data['role']]);

        return back()->with('success', 'Role updated.');
    }

    /** Remove staff access; they stay a member, so their family and bookings are untouched. */
    public function destroy(Request $request, Studio $studio, StudioUser $studioUser): RedirectResponse
    {
        if ($studioUser->role === 'owner') {
            return back()->with('error', 'Owners can’t be removed.');
        }
        $studioUser->update(['role' => 'member']);

        return back()->with('success', 'Staff access removed.');
    }
}
