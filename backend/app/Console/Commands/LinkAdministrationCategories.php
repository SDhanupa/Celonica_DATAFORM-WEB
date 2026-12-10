<?php

namespace App\Console\Commands;

use App\Services\AdministrationCategoryLink;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LinkAdministrationCategories extends Command
{
    protected $signature = 'administrations:link-categories {--relink : Also recompute rows that already have a category link}';
    protected $description = 'Link Administration rows to their category (administrations.category_id)';

    public function handle(): int
    {
        $linked = DB::transaction(fn () => AdministrationCategoryLink::linkAll((bool) $this->option('relink')));
        $this->info("Linked $linked rows.");

        $rows = DB::table('administrations')->where('section', 'Location')
            ->selectRaw("count(*) AS total, count(category_id) AS linked,
                count(*) FILTER (WHERE category = 'GN' AND category_id IS NOT NULL) AS places")
            ->first();
        $this->line("Location rows: {$rows->total}, linked: {$rows->linked} ({$rows->places} places), not linked: " . ($rows->total - $rows->linked));
        return self::SUCCESS;
    }
}
