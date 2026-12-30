<?php

namespace App\Console\Commands;

use App\Models\Studio;
use Illuminate\Console\Attributes\AsCommand;
use Illuminate\Console\Command;

/**
 * For Loft's owner (decision 61): see which studios search engines are told about, and keep a
 * studio out of search (or let it back in), for example a test studio. Run it in Render's shell:
 *
 *   php artisan loft:search                   every real studio, and whether it's in search
 *   php artisan loft:search my-test --hide    keep it out of search engines and the sitemap
 *   php artisan loft:search my-test --show    let it back in (it still needs classes coming up)
 *
 * The studio's owner can change the same thing on Admin → Settings.
 */
#[AsCommand(name: 'loft:search', description: 'List which studios are in search engines, or hide or show one')]
class StudioSearchCommand extends Command
{
    protected $signature = 'loft:search
        {studio? : The studio’s address (slug), as in loftstudio.app/<slug>}
        {--hide : Keep the studio out of search engines and the sitemap}
        {--show : Let search engines show the studio again}';

    public function handle(): int
    {
        if ($this->option('hide') && $this->option('show')) {
            $this->error('Choose --hide or --show, not both.');

            return self::FAILURE;
        }
        if ($this->argument('studio') === null) {
            if ($this->option('hide') || $this->option('show')) {
                $this->error('Name the studio to hide or show, e.g. php artisan loft:search my-test --hide');

                return self::FAILURE;
            }
            $rows = Studio::query()->whereNull('demo_expires_at')->orderBy('slug')->get()
                ->map(fn (Studio $s) => [$s->slug, $s->name, $s->listedInSearch() ? 'yes' : 'no', $s->searchListing() ?? '']);
            $this->table(['Address', 'Studio', 'In search', 'Why not'], $rows->all());

            return self::SUCCESS;
        }

        $studio = Studio::where('slug', (string) $this->argument('studio'))->first();
        if (! $studio) {
            $this->error('No studio at '.$this->argument('studio').'.');

            return self::FAILURE;
        }
        if ($this->option('hide') || $this->option('show')) {
            $studio->update(['settings' => ['show_in_search' => (bool) $this->option('show')] + ($studio->settings ?? [])]);
        }

        $studio->refresh();
        $why = $studio->searchListing();
        $this->info($why === null
            ? "{$studio->name} is in search engines and the sitemap."
            : "{$studio->name} is kept out of search engines and the sitemap. {$why}");

        return self::SUCCESS;
    }
}
