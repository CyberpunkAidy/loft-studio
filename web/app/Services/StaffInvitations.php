<?php

namespace App\Services;

use App\Mail\StudioMessage;
use App\Models\Studio;
use App\Models\StudioUser;
use App\Models\User;

/**
 * Inviting staff (decision 59). Someone added on the Staff page who has no Loft account yet, or
 * whose account was imported and never used, gets a studio-branded email with a link to choose a
 * password. The link lasts 7 days and stops working once used (it's the same signed welcome link
 * imported members get, decision 37). Until they sign in, the Staff page shows the invitation as
 * waiting, with Resend invite for a fresh link.
 */
class StaffInvitations
{
    public const LINK_DAYS = 7;

    public function __construct(private readonly Messages $messages, private readonly MemberInvitations $members) {}

    /** Whether making $user staff should email them an invitation: nobody has signed in to the account yet. */
    public function needed(User $user, bool $newAccount): bool
    {
        return $newAccount || $this->members->needsPassword($user);
    }

    /** Invited, and not signed in since. */
    public function pending(StudioUser $membership): bool
    {
        return $membership->invited_at !== null && $membership->invitation_accepted_at === null;
    }

    /** Email the invitation (a demo studio emails nobody) and note when it went. */
    public function send(Studio $studio, StudioUser $membership, User $by): void
    {
        $user = $membership->user;
        $this->messages->email($user, $this->invitation($studio, $membership, $by), "staff-invitation:studio:{$studio->id}:user:{$user->id}:".now()->format('YmdHi'));
        $membership->forceFill(['invited_at' => now()])->save();
    }

    public function invitation(Studio $studio, StudioUser $membership, User $by): StudioMessage
    {
        $user = $membership->user;
        $role = $membership->role === 'instructor' ? 'an instructor' : 'an admin';

        return new StudioMessage(
            $studio,
            "Join {$studio->name} on ".config('app.name'),
            [
                "{$by->first_name} added you to {$studio->name} as {$role}. {$studio->name} uses ".config('app.name').' for classes, bookings and check-in.',
                'Choose a password to get started. The link works for '.self::LINK_DAYS.' days.',
            ],
            ['Your email' => $user->email, 'Your role' => $membership->role === 'instructor'
                ? 'Instructor: today’s classes, rosters and check-in'
                : 'Admin: classes, members, sales and settings'],
            [
                'After that, sign in at '.route('studio.login', $studio).' with your email and password.',
                "If the link runs out, ask {$studio->name} to send it again, or choose “Forgot your password?” when you sign in.",
            ],
            $this->members->welcomeUrl($studio, $user, self::LINK_DAYS),
            'Choose your password',
            'staff_invitation',
        );
    }

    /** They signed in, with any password: every invitation waiting on them is done. */
    public static function signedIn(int $userId): void
    {
        StudioUser::where('user_id', $userId)->whereNotNull('invited_at')->whereNull('invitation_accepted_at')
            ->update(['invitation_accepted_at' => now()]);
    }
}
