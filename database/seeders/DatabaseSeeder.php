<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds nothing: no account, and so no password, exists until someone registers or runs one of the
 * optional seeders on purpose (design "Open questions"; NFR-3: no credentials in the repository).
 *
 * Optional data, each run on request against the running stack:
 *   docker compose run --rm app php artisan db:seed --class=DemoSeeder --force
 *   docker compose run --rm app php artisan db:seed --class=PerformanceSeeder --force
 *
 * Seeders run in the production app image, which has no dev dependencies: they must never call
 * fake() or a model factory (Faker is missing there). They build every row with explicit values.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->command?->info('Nothing is seeded by default. Optional: --class=DemoSeeder or --class=PerformanceSeeder.');
    }
}
