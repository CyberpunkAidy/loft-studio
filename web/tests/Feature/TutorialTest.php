<?php

namespace Tests\Feature;

use App\Models\Studio;
use App\Models\StudioUser;
use App\Models\User;
use App\Services\Tutorial;
use Tests\TestCase;

/** The guided tour (decision 55): offered once, followed step by step, skipped, hidden and picked up again, per person per studio. */
class TutorialTest extends TestCase
{
    public function test_a_new_studio_owner_is_offered_the_tour_and_can_follow_it_to_the_end(): void
    {
        $this->post('/signup', [
            'first_name' => 'Olivia', 'last_name' => 'Owens', 'email' => 'olivia@example.com', 'password' => 'long-enough',
            'studio_name' => 'Skyline Aerial', 'slug' => 'skyline', 'timezone' => 'America/Denver', 'currency' => 'usd', 'terms' => '1', 'heard_from' => 'search',
        ])->assertRedirect('/skyline/admin');
        $studio = Studio::where('slug', 'skyline')->sole();
        $owner = User::where('email', 'olivia@example.com')->sole();
        $base = '/skyline/admin';

        // The first visit offers it, on the dashboard only.
        $this->get($base)->assertOk()->assertSee('New to Loft? Take the guided tour')->assertSee('11 short steps set up Skyline Aerial');
        $this->get("{$base}/programs")->assertOk()->assertDontSee('New to Loft?');

        // Starting opens the first step; its admin page shows the bar with what to do there.
        $this->post("{$base}/tutorial/start")->assertRedirect("{$base}/tutorial/studio");
        $this->get("{$base}/tutorial/studio")->assertOk()->assertSee('Step 1 of 11')->assertSee('Open Settings');
        $this->get("{$base}/settings")->assertOk()
            ->assertSee('data-tour-step="studio"', false)
            ->assertSee('data-tour="studio"', false)
            ->assertSee('choose your brand color, and check the time zone');
        // Elsewhere the bar says which step is next and links to its page; the offer has gone.
        $this->get($base)->assertOk()->assertDontSee('New to Loft?')->assertSee('Your studio’s details')->assertSee('Open Settings');

        // A step Loft can't see counts as done when they move on.
        $this->post("{$base}/tutorial/studio/next")->assertRedirect("{$base}/tutorial/season");

        // A step Loft can see offers "Skip for now" until it's done, then ticks itself off.
        $this->get("{$base}/seasons")->assertOk()->assertSee('Under Add a season')->assertSee('Skip for now');
        $studio->seasons()->create(['name' => 'Fall', 'starts_on' => '2026-09-01', 'ends_on' => '2026-12-19', 'is_current' => true]);
        $this->get("{$base}/seasons")->assertOk()->assertSee('Next step')->assertDontSee('Skip for now');
        $this->post("{$base}/tutorial/season/next")->assertRedirect("{$base}/tutorial/classes");

        // The rest of the setup, as the owner does it on each page.
        $this->program($studio);
        $studio->update(['stripe_account_id' => 'acct_test', 'stripe_charges_enabled' => true, 'stripe_details_submitted' => true]);
        $this->plan($studio, ['stripe_product_id' => 'prod_test', 'stripe_price_id' => 'price_test']);
        $this->waiver($studio);
        foreach (['classes' => 'stripe', 'stripe' => 'plans', 'plans' => 'waiver', 'waiver' => 'import'] as $step => $next) {
            $this->post("{$base}/tutorial/{$step}/next")->assertRedirect("{$base}/tutorial/{$next}");
        }
        $this->post("{$base}/tutorial/import/skip")->assertRedirect("{$base}/tutorial/booking");
        foreach (['booking' => 'checkin', 'checkin' => 'door', 'door' => 'team'] as $step => $next) {
            $this->post("{$base}/tutorial/{$step}/next")->assertRedirect("{$base}/tutorial/{$next}");
        }

        // Moving past the last step finishes the tour; what wasn't done shows as skipped.
        $this->get("{$base}/tutorial/team")->assertOk()->assertSee('Step 11 of 11')->assertSee('Skip for now and finish');
        $this->post("{$base}/tutorial/team/next")->assertRedirect("{$base}/tutorial")->assertSessionHas('success');
        $member = StudioUser::where('studio_id', $studio->id)->where('user_id', $owner->id)->sole();
        $this->assertNotNull($member->tutorial_finished_at);
        $tour = app(Tutorial::class)->progress($studio, $member);
        $this->assertSame(9, $tour['done']);
        $this->assertSame(Tutorial::SKIPPED, $tour['steps']['import']['status']);
        $this->assertSame(Tutorial::SKIPPED, $tour['steps']['team']['status']);
        $this->get("{$base}/tutorial")->assertOk()->assertSee('9 of 11')->assertSee('Take the tour again');
        $this->get("{$base}/programs")->assertOk()->assertDontSee('data-tour-step', false);

        // Taking it again starts from the first step; what Loft can see stays done.
        $this->post("{$base}/tutorial/restart")->assertRedirect("{$base}/tutorial/studio");
        $member->refresh();
        $this->assertNull($member->tutorial_finished_at);
        $this->assertNull($member->tutorial_steps);
        $this->get("{$base}/tutorial")->assertOk()->assertSee('5 of 11');
    }

    public function test_hiding_the_tour_keeps_the_place_and_it_can_be_picked_up_again(): void
    {
        $studio = $this->studio();
        $base = "/{$studio->slug}/admin";
        $this->actingAs($this->userIn($studio, 'owner'));
        $this->post("{$base}/tutorial/start");
        $this->post("{$base}/tutorial/studio/next");

        // Hidden from another admin page: they stay there, without the bar, and it isn't offered again.
        $this->from("{$base}/programs?page=2")->post("{$base}/tutorial/dismiss")
            ->assertRedirect("{$base}/programs?page=2")->assertSessionHas('status');
        $this->get("{$base}/programs")->assertOk()->assertDontSee('data-tour-step', false);
        $this->get($base)->assertOk()->assertDontSee('New to Loft?');
        $this->get("{$base}/tutorial")->assertOk()->assertSee('The tour is hidden')->assertSee('step 2, Add a season');

        // Picked up again where they left it, and the bar follows the step page they open.
        $this->post("{$base}/tutorial/start")->assertRedirect("{$base}/tutorial/season");
        $this->get("{$base}/programs")->assertOk()->assertSee('data-tour-step="season"', false);
        $this->get("{$base}/tutorial/plans")->assertOk();
        $this->get("{$base}/programs")->assertOk()->assertSee('data-tour-step="plans"', false);

        // From the tour's own pages, hiding goes to the dashboard; a link from another site never leaves this one.
        $this->from("{$base}/tutorial/plans")->post("{$base}/tutorial/dismiss")->assertRedirect($base);
        $this->post("{$base}/tutorial/start", ['step' => 'waiver'])->assertRedirect("{$base}/tutorial/waiver");
        $this->from("https://elsewhere.example{$base}/programs")->post("{$base}/tutorial/dismiss")->assertRedirect("{$base}/programs");
        $this->from('https://elsewhere.example/somewhere')->post("{$base}/tutorial/dismiss")->assertRedirect($base);
    }

    public function test_progress_is_kept_per_person_per_studio(): void
    {
        $studio = $this->studio();
        $second = $this->studio();
        $owner = $this->userIn($studio, 'owner');
        $second->studioUsers()->create(['user_id' => $owner->id, 'role' => 'owner']); // the same person runs another studio
        $partner = $this->userIn($studio, 'admin');

        $this->actingAs($owner)->post("/{$studio->slug}/admin/tutorial/start");
        $this->post("/{$studio->slug}/admin/tutorial/studio/next");
        $this->post("/{$studio->slug}/admin/tutorial/season/skip");
        $mine = StudioUser::where('studio_id', $studio->id)->where('user_id', $owner->id)->sole();
        $this->assertSame(['studio' => Tutorial::DONE, 'season' => Tutorial::SKIPPED], $mine->tutorial_steps);
        $this->assertSame('classes', $mine->tutorial_step);

        // At their other studio they haven't started, so it's offered there.
        $this->get("/{$second->slug}/admin")->assertOk()->assertSee('New to Loft?');
        $this->assertNull(StudioUser::where('studio_id', $second->id)->where('user_id', $owner->id)->sole()->tutorial_started_at);

        // Another admin at the same studio has their own tour, but what Loft can see is done for everyone:
        // the season, and (with two staff) inviting the team.
        $studio->seasons()->create(['name' => 'Fall', 'starts_on' => '2026-09-01', 'ends_on' => '2026-12-19']);
        $this->actingAs($partner)->get("/{$studio->slug}/admin")->assertOk()->assertSee('New to Loft?');
        $this->get("/{$studio->slug}/admin/tutorial")->assertOk()->assertSee('2 of 11');
        $this->actingAs($owner)->get("/{$studio->slug}/admin/tutorial")->assertOk()->assertSee('3 of 11');
    }

    public function test_instructors_get_the_check_in_steps_only(): void
    {
        $studio = $this->studio();
        $base = "/{$studio->slug}/admin";
        $this->actingAs($this->userIn($studio, 'instructor'));

        $this->get("{$base}/checkin")->assertOk()->assertSee('New to Loft? Take the guided tour')->assertSee('2 short steps show you check-in');
        $this->post("{$base}/tutorial/start")->assertRedirect("{$base}/tutorial/checkin");
        $this->get("{$base}/tutorial")->assertOk()->assertSee('0 of 2')->assertDontSee('Connect Stripe');
        $this->get("{$base}/checkin")->assertOk()->assertSee('data-tour-step="checkin"', false)->assertSee('press Here as each person arrives');
        $this->get("{$base}/tutorial/stripe")->assertNotFound();
        $this->post("{$base}/tutorial/stripe/next")->assertNotFound();

        $this->post("{$base}/tutorial/checkin/next")->assertRedirect("{$base}/tutorial/door");
        $this->post("{$base}/tutorial/door/next")->assertRedirect("{$base}/tutorial");
        $this->get("{$base}/tutorial")->assertOk()->assertSee('2 of 2')->assertSee('You’ve finished the tour');
    }

    public function test_every_step_page_renders(): void
    {
        $studio = $this->studio(['stripe_account_id' => 'acct_test', 'stripe_charges_enabled' => true]);
        $this->waiver($studio);
        $this->actingAs($this->userIn($studio, 'owner'));

        $this->get("/{$studio->slug}/admin/tutorial")->assertOk()->assertSee('Start the tour');
        foreach (Tutorial::STEPS as $i => $step) {
            // Before starting, each page offers to start the tour there.
            $this->get("/{$studio->slug}/admin/tutorial/{$step}")->assertOk()->assertSee('Step '.($i + 1).' of 11')->assertSee('Start the tour here');
        }
        $this->get("/{$studio->slug}/admin/tutorial/stripe")->assertSee('<span class="badge">Done</span>', false);
        $this->get("/{$studio->slug}/admin/tutorial/booking")
            ->assertSee('value="'.route('studio.schedule', ['studio' => $studio]).'"', false)
            ->assertSee('data-copy="#tour-schedule-link"', false);
        $this->get("/{$studio->slug}/admin/tutorial/nope")->assertNotFound();
    }

    public function test_members_cant_open_it_and_demo_studios_dont_offer_it(): void
    {
        $studio = $this->studio();
        $this->actingAs($this->userIn($studio))->get("/{$studio->slug}/admin/tutorial")->assertForbidden();

        $tutorial = app(Tutorial::class);
        $owner = $this->userIn($studio, 'owner');
        $this->assertTrue($tutorial->offers($studio, $owner->membershipIn($studio)));

        $demo = $this->studio(['demo_expires_at' => now()->addDay()]);
        $demoOwner = $this->userIn($demo, 'owner');
        $this->assertFalse($tutorial->offers($demo, $demoOwner->membershipIn($demo)));
    }
}
