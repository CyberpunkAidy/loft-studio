<?php

namespace App\Http\Controllers;

use App\Models\Studio;
use Illuminate\Http\Response;

/**
 * loftstudio.app/sitemap.xml (decision 60): Loft's own pages that belong in search, and the public
 * schedule of every studio listed in search (Studio::listedInSearch: not a demo, not turned off on
 * Settings, not paused, with classes coming up), so each studio can be found by name. Sign-in, the
 * ads page and anything behind a sign-in are left out.
 */
class SitemapController extends Controller
{
    public function __invoke(): Response
    {
        $urls = collect(['home', 'pricing', 'for.aerial', 'for.pole', 'demo', 'signup', 'terms', 'privacy'])
            ->map(fn (string $name) => ['loc' => route($name), 'lastmod' => null]);

        Studio::query()->whereNull('demo_expires_at')->orderBy('id')->each(function (Studio $studio) use ($urls) {
            if ($studio->listedInSearch()) {
                $urls->push(['loc' => route('studio.schedule', ['studio' => $studio]), 'lastmod' => $studio->updated_at?->toDateString()]);
            }
        });

        return response()->view('sitemap', ['urls' => $urls], 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
