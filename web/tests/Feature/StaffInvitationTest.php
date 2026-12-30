<?php

namespace Tests\Feature;

use App\Mail\StudioMessage;
use App\Models\Studio;
use App\Models\StudioUser;
use App\Models\User;
use App\Services\MemberInvitations;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** Staff invitations (decision 59): a 7-day link to choose a password, and Resend invite until they sign in. */
class StaffInvitationTest extends TestCase
{
    private function invitations(string $email): Collection
    {
        return Mail::queued(StudioMessage::class, fn ($m) => $m->kind === 'staff_invitation' && $m->hasTo($email))->values();
    }

    private function addCam(Studio $studio): User
    {
        $this->post("/{$studio->slug}/admin/staff", ['email' => 'cam@example.com', 'first_name' => 'Cam', 'last_name' => 'Rivera', 'role' => 'instructor'])
            ->assertSessionHas('success', 'Cam Rivera is now an instructor. We emailed them a link to choose a password. It works for 7 days.');

        return User::where('email', 'cam@example.com')->sole();
    }

    public function test_a_new_instructor_gets_a_link_that_lasts_seven_days(): void
    {
        Mail::fake();
        $studio = $this->studio(['name' => 'Skyline Aerial']);
        $owner = $this->userIn($studio, 'owner', ['first_name' => 'Ana']);
        $this->actingAs($owner);
        $cam = $this->addCam($studio);

        $mail = $this->invitations('cam@example.com')->sole();
        $this->assertSame('Join Skyline Aerial on Loft', $mail->headline);
        $this->assertStringContainsString('Ana added you to Skyline Aerial as an instructor.', $mail->lines[0]);
        $this->assertSame('Choose your password', $mail->actionLabel);
        $this->get("/{$studio->slug}/admin/staff")->assertSee('Hasn’t signed in yet')->assertSee('Resend invite</button>', false);

        // Still good on day 6; staff wording; choosing a password signs them in to the admin.
        auth()->logout();
        $this->travel(6)->days();
        $this->get($mail->actionUrl)->assertOk()->assertSee('You’ve been added to Skyline Aerial as an instructor')->assertSee('open check-in');
        $this->post($mail->actionUrl, ['password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertRedirect("/{$studio->slug}/admin");
        $this->assertAuthenticatedAs($cam);
        $this->assertTrue(Hash::check('new-password-1', $cam->fresh()->password));
        $this->assertNotNull(StudioUser::where('user_id', $cam->id)->sole()->invitation_accepted_at);

        // Used: the link stops working, and the Staff page no longer offers a resend.
        auth()->logout();
        $this->get($mail->actionUrl)->assertRedirect("/{$studio->slug}/login");
        $this->actingAs($owner)->get("/{$studio->slug}/admin/staff")->assertDontSee('Hasn’t signed in yet')->assertDontSee('Resend invite</button>', false);
    }

    public function test_the_link_runs_out_after_seven_days_and_resend_sends_a_fresh_one(): void
    {
        Mail::fake();
        $studio = $this->studio();
        $owner = $this->userIn($studio, 'owner');
        $this->actingAs($owner);
        $cam = $this->addCam($studio);
        $row = StudioUser::where('user_id', $cam->id)->sole();
        $resend = "/{$studio->slug}/admin/staff/{$row->id}/invite";

        $this->post($resend)->assertSessionHas('error', 'We just emailed Cam Rivera. Give it a minute, and ask them to check spam and promotions.');
        $this->assertCount(1, $this->invitations('cam@example.com'));

        $this->travel(7 * 24 * 60 + 1)->minutes();
        $old = $this->invitations('cam@example.com')->sole()->actionUrl;
        $this->get($old)->assertRedirect("/{$studio->slug}/login")->assertSessionHas('warning');

        $this->post($resend)->assertSessionHas('success', 'We emailed Cam Rivera a new link to choose a password. It works for 7 days.');
        $fresh = $this->invitations('cam@example.com')->last()->actionUrl;
        $this->assertNotSame($old, $fresh);
        auth()->logout();
        $this->get($fresh)->assertOk();

        // Instructors can't send invitations.
        $this->actingAs($this->userIn($studio, 'instructor'))->post($resend)->assertForbidden();
    }

    public function test_signing_in_any_other_way_finishes_the_invitation(): void
    {
        Mail::fake();
        $studio = $this->studio();
        $owner = $this->userIn($studio, 'owner');
        $this->actingAs($owner);
        $cam = $this->addCam($studio);
        $row = StudioUser::where('user_id', $cam->id)->sole();

        // Forgot password, then a new password from that email.
        $token = Password::broker()->createToken($cam);
        auth()->logout();
        $this->post('/reset-password', ['token' => $token, 'email' => 'cam@example.com', 'password' => 'another-pass-1', 'password_confirmation' => 'another-pass-1']);
        $this->assertNotNull($row->fresh()->invitation_accepted_at);
        $this->travel(2)->minutes();
        $this->actingAs($owner)->post("/{$studio->slug}/admin/staff/{$row->id}/invite")->assertSessionHas('error', 'Cam Rivera has already signed in.');

        // Signing in on the web, or in the app, does the same.
        $row->update(['invitation_accepted_at' => null]);
        auth()->logout();
        $this->post('/login', ['email' => 'cam@example.com', 'password' => 'another-pass-1'])->assertRedirect();
        $this->assertNotNull($row->fresh()->invitation_accepted_at);
        $row->update(['invitation_accepted_at' => null]);
        $this->postJson('/api/v1/auth/tokens', ['email' => 'cam@example.com', 'password' => 'another-pass-1', 'device_name' => 'Phone'])->assertSuccessful();
        $this->assertNotNull($row->fresh()->invitation_accepted_at);
    }

    public function test_who_gets_an_invitation(): void
    {
        Mail::fake();
        $studio = $this->studio();
        $this->actingAs($this->userIn($studio, 'owner'));

        // Someone with an account they use: no email.
        $existing = $this->userIn($studio, 'member', ['first_name' => 'Pat', 'last_name' => 'Ng']);
        $this->post("/{$studio->slug}/admin/staff", ['email' => $existing->email, 'role' => 'admin'])
            ->assertSessionHas('success', 'Pat Ng is now an admin. They sign in with their usual password.');
        $this->assertCount(0, $this->invitations($existing->email));

        // A member brought over by an import who never signed in: invited.
        $imported = $this->userIn($studio, 'member', ['first_name' => 'Ivy', 'last_name' => 'Lo']);
        $imported->forceFill(['import_id' => DB::table('imports')->insertGetId(['studio_id' => $studio->id, 'kind' => 'people', 'file_name' => 'members.csv', 'created_at' => now(), 'updated_at' => now()])])->save();
        $this->post("/{$studio->slug}/admin/staff", ['email' => $imported->email, 'role' => 'instructor'])
            ->assertSessionHas('success', 'Ivy Lo is now an instructor. We emailed them a link to choose a password. It works for 7 days.');
        $this->assertCount(1, $this->invitations($imported->email));

        // Staff invitations aren't counted with imported members waiting to sign in.
        $this->assertSame(0, app(MemberInvitations::class)->waiting($studio)->whereNull('import_id')->count());
        $this->assertSame(0, app(MemberInvitations::class)->waiting($studio)->where('user_id', User::where('email', 'cam@example.com')->value('id'))->count());

        // A demo studio emails nobody.
        $demo = $this->studio(['demo_expires_at' => now()->addDay()]);
        $this->actingAs($this->userIn($demo, 'owner'));
        $this->post("/{$demo->slug}/admin/staff", ['email' => 'demo-cam@example.com', 'first_name' => 'Cam', 'last_name' => 'Demo', 'role' => 'instructor']);
        $this->assertCount(0, $this->invitations('demo-cam@example.com'));
    }

    public function test_staff_invited_before_this_are_marked_as_waiting(): void
    {
        $studio = $this->studio();
        $waiting = $this->userIn($studio, 'instructor', ['email' => 'waiting@example.com']);
        $used = $this->userIn($studio, 'instructor', ['email' => 'used@example.com']);
        $older = $this->userIn($studio, 'admin', ['email' => 'older@example.com']);
        $older->forceFill(['created_at' => now()->subYear()])->save(); // had an account before being added
        foreach (['waiting@example.com', 'older@example.com'] as $email) {
            DB::table('password_reset_tokens')->insert(['email' => $email, 'token' => 'x', 'created_at' => now()]);
        }

        (require database_path('migrations/2026_12_30_000001_staff_invitations.php'))->up();

        $row = fn (User $u) => StudioUser::where('user_id', $u->id)->sole();
        $this->assertNotNull($row($waiting)->invited_at);
        $this->assertNull($row($used)->invited_at);
        $this->assertNull($row($older)->invited_at);
    }
}
