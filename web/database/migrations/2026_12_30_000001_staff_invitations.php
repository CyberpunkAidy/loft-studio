<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Staff invitations (decision 59). Staff added before this were sent a password reset link that
 * lasted an hour, and nothing noted the invitation. Mark the ones still waiting as invited, so the
 * Staff page shows them and offers Resend invite: staff whose account was made when they were
 * added, and whose reset link was never used (a used link deletes its row).
 */
return new class extends Migration
{
    public function up(): void
    {
        $waiting = DB::table('password_reset_tokens')->pluck('created_at', 'email');
        if ($waiting->isEmpty()) {
            return;
        }
        DB::table('studio_users')
            ->join('users', 'users.id', '=', 'studio_users.user_id')
            ->whereIn('studio_users.role', ['instructor', 'admin'])
            ->whereNull('studio_users.invited_at')
            ->whereNull('users.demo_expires_at')
            ->whereIn('users.email', $waiting->keys())
            ->get(['studio_users.id', 'studio_users.created_at as added_at', 'users.created_at as account_at', 'users.email'])
            ->each(function ($row) use ($waiting) {
                $added = Carbon::parse($row->added_at);
                if (abs(Carbon::parse($row->account_at)->diffInSeconds($added)) > 300) {
                    return; // they had an account before they were added
                }
                DB::table('studio_users')->where('id', $row->id)->update(['invited_at' => $waiting[$row->email] ?? $added]);
            });
    }

    public function down(): void
    {
        // Nothing to undo: invited_at is the same column imported members use.
    }
};
