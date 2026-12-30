<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Decision 60: a sitemap, the aerial and pole pages, studio descriptions, and what stays out of search. */
class SeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sitemap_lists_lofts_pages_and_real_studios_only(): void
    {
        $real = $this->studio(['slug' => 'real-aerial']);
        $this->studio(['slug' => 'demo-abc123', 'demo_expires_at' => now()->addDay()]);
        $this->studio(['slug' => 'paused-pole', 'comped_at' => null, 'trial_ends_at' => now()->subDays(60)]);

        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);
        $locs = [];
        foreach ($xml->url as $url) {
            $locs[] = (string) $url->loc;
        }

        foreach (['home', 'pricing', 'for.aerial', 'for.pole', 'demo', 'signup', 'terms', 'privacy'] as $name) {
            $this->assertContains(route($name), $locs);
        }
        $this->assertContains(route('studio.schedule', ['studio' => $real]), $locs);
        $this->assertNotContains(route('owners'), $locs);
        $this->assertEmpty(array_filter($locs, fn ($l) => str_contains($l, 'demo-abc123') || str_contains($l, 'paused-pole')));
        $this->assertStringContainsString('<lastmod>'.$real->updated_at->toDateString().'</lastmod>', $response->getContent());
    }

    public function test_robots_txt_points_to_the_sitemap(): void
    {
        $this->assertStringContainsString('Sitemap: https://loftstudio.app/sitemap.xml', file_get_contents(public_path('robots.txt')));
    }

    public function test_the_aerial_and_pole_pages_are_ready_for_search(): void
    {
        foreach (['/aerial-studio-software' => ['for.aerial', 'Aerial studio software for silks, lyra and trapeze', 'for.pole'],
            '/pole-studio-software' => ['for.pole', 'Pole studio software: booking, courses and waivers', 'for.aerial']] as $path => [$route, $title, $other]) {
            $html = $this->get($path)->assertOk()
                ->assertSee("<title>{$title} · Loft</title>", false)
                ->assertSee('<meta name="description" content="', false)
                ->assertSee('<link rel="canonical" href="'.route($route).'">', false)
                ->assertSee('href="'.route('demo').'"', false)
                ->assertSee('href="'.route('signup').'"', false)
                ->assertSee('href="'.route($other).'"', false)
                ->assertSee('$49 a month')
                ->assertDontSee('noindex')
                ->assertDontSee('connect.facebook.net')
                ->getContent();

            preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
            $data = json_decode($m[1], true);
            $this->assertSame(['SoftwareApplication', 'FAQPage'], array_column($data['@graph'], '@type'));
            $this->assertSame('49.00', $data['@graph'][0]['offers']['price']);
            $this->assertNotEmpty($data['@graph'][1]['mainEntity']);
            preg_match_all('#<img src="([^"]+)"#', $html, $imgs);
            foreach ($imgs[1] as $src) {
                $this->assertFileExists(public_path(parse_url($src, PHP_URL_PATH)));
            }
        }
    }

    public function test_the_home_page_names_aerial_and_pole_and_links_their_pages(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('<title>Studio software for aerial, pole and dance studios · Loft</title>', false)
            ->assertSee('href="'.route('for.aerial').'">Aerial studios</a>', false)
            ->assertSee('href="'.route('for.pole').'">Pole studios</a>', false)
            ->assertDontSee('google-site-verification');

        config(['loft.marketing.google_site_verification' => 'abc123-token']);
        $this->get('/')->assertSee('<meta name="google-site-verification" content="abc123-token">', false);
        $this->get('/pricing')->assertDontSee('google-site-verification');
    }

    public function test_a_studio_schedule_describes_its_classes_and_points_filters_to_itself(): void
    {
        $studio = $this->studio(['name' => 'Skyline Aerial']);
        foreach (['Silks Basics', 'Lyra Flow'] as $title) {
            $this->classSession($this->program($studio, ['title' => $title]), ['starts_at' => now()->addDays(2)]);
        }
        $this->classSession($this->program($studio, ['title' => 'Old Trapeze']), ['starts_at' => now()->subDays(2)]);
        $canonical = '<link rel="canonical" href="'.route('studio.schedule', ['studio' => $studio]).'">';

        $this->get("/{$studio->slug}")->assertOk()
            ->assertSee('<meta name="description" content="Book classes at Skyline Aerial: Lyra Flow and Silks Basics. See the schedule', false)
            ->assertSee($canonical, false)
            ->assertDontSee('noindex');
        $this->get("/{$studio->slug}?group=kids")->assertOk()->assertSee($canonical, false)->assertDontSee('<meta name="description"', false);
        $this->get("/{$studio->slug}/plans")->assertOk()->assertSee('<meta name="description" content="Memberships, class packs and drop-ins at Skyline Aerial.', false);
    }

    public function test_demo_studios_and_sign_in_pages_stay_out_of_search(): void
    {
        $demo = $this->studio(['demo_expires_at' => now()->addDay()]);
        $this->get("/{$demo->slug}")->assertOk()->assertSee('<meta name="robots" content="noindex">', false);

        $studio = $this->studio();
        foreach (["/{$studio->slug}/login", '/login', '/forgot-password'] as $path) {
            $this->get($path)->assertOk()->assertSee('<meta name="robots" content="noindex">', false);
        }
        $this->get('/signup')->assertOk()->assertDontSee('noindex')->assertSee('<meta name="description" content="Start your studio on Loft', false);
        $this->get('/owners')->assertOk()->assertSee('noindex');
    }

    public function test_the_new_page_addresses_cant_be_taken_by_a_studio(): void
    {
        foreach (['aerial-studio-software', 'pole-studio-software', 'sitemap'] as $slug) {
            $this->assertContains($slug, config('loft.reserved_slugs'));
        }
    }
}
