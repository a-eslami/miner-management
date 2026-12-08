<?php

namespace Tests\Feature\Performance;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use Database\Seeders\PerformanceSeeder;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * NFR-7: with 100 miners and 100 audit entries per miner, the miner list and a miner page respond
 * in under 500 ms (task 13c; design "Testing strategy" TS6 NFR-7, "Traceability table" row NFR-7,
 * TS9 item 17).
 *
 * Measured in process inside the test container: server-side time of a request through the HTTP
 * kernel, with hrtime(), the median of 5 requests after one warm-up. The 500 ms threshold is the
 * requirement's and is never relaxed. Set NFR7_REPORT=1 to print the medians on stderr, e.g.
 *
 *     docker compose run --rm test env NFR7_REPORT=1 php artisan test --group=performance
 *
 * The companions are deterministic: the number of queries does not grow with the data, and the
 * index that serves a miner's history exists and is used.
 */
final class PageLoadTest extends TestCase
{
    use RefreshDatabase;

    private const THRESHOLD_MS = 500.0;

    private const RUNS = 5;

    #[Group('req-nfr7')]
    #[Group('performance')]
    public function test_nfr7_list_and_miner_page_median_under_500ms(): void
    {
        $user = User::factory()->create();
        $seeder = new PerformanceSeeder;
        $seeder->setContainer($this->app);
        $seeder->__invoke(['userId' => $user->id]);

        $this->assertSame(PerformanceSeeder::MINERS, DB::table('miners')->where('user_id', $user->id)->count());
        $this->assertSame(PerformanceSeeder::MINERS * PerformanceSeeder::LOGS_PER_MINER, DB::table('pool_change_logs')->count());

        $miner = Miner::query()->where('user_id', $user->id)->orderBy('id')->firstOrFail();
        $this->assertSame(PerformanceSeeder::LOGS_PER_MINER, DB::table('pool_change_logs')->where('miner_id', $miner->id)->count());

        $this->actingAs($user);

        $pages = [
            'miner list, page 1' => [route('miners.index'), '[data-miner-row]'],
            'miner page with 100 entries' => [route('miners.show', $miner), '[data-pool-history] [data-history-row]'],
        ];

        $medians = [];

        foreach ($pages as $label => [$url, $rowSelector]) {
            // Warm-up: compiled views, autoloading, prepared statement caches.
            $this->assertPage($this->get($url), $rowSelector, $label.', warm-up');

            $timings = [];
            for ($run = 1; $run <= self::RUNS; $run++) {
                $started = hrtime(true);
                $response = $this->get($url);
                $timings[] = (hrtime(true) - $started) / 1e6;

                // Checked outside the timed part.
                $this->assertPage($response, $rowSelector, "{$label}, run {$run}");
            }

            sort($timings);
            $medians[$label] = $timings[intdiv(self::RUNS, 2)];

            if (getenv('NFR7_REPORT') === '1') {
                fwrite(STDERR, sprintf(
                    "\nNFR-7 %s: median %.1f ms (runs, sorted: %s ms)\n",
                    $label,
                    $medians[$label],
                    implode(', ', array_map(fn (float $ms): string => sprintf('%.1f', $ms), $timings)),
                ));
            }
        }

        foreach ($medians as $label => $median) {
            $this->assertLessThan(self::THRESHOLD_MS, $median, sprintf('%s: median %.1f ms', $label, $median));
        }
    }

    /**
     * The list runs as many queries for 25 miners as for 1, and the miner page as many for 100
     * entries as for 1: no query per row (N+1).
     */
    #[Group('req-nfr7')]
    #[Group('performance')]
    public function test_nfr7_query_count_independent_of_data_size(): void
    {
        $small = User::factory()->create();
        $smallMiner = Miner::factory()->for($small)->create();
        PoolChangeLog::factory()->forMiner($smallMiner)->create();

        $large = User::factory()->create();
        $largeMiners = Miner::factory()->for($large)->count(25)->create();
        $busyMiner = $largeMiners->first();
        PoolChangeLog::factory()->forMiner($busyMiner)->count(100)->create();

        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries++;
        });

        $count = function (User $user, string $url, string $rowSelector, int $rows) use (&$queries): int {
            $this->actingAs($user);
            $this->get($url)->assertOk(); // warm-up
            $queries = 0;
            $response = $this->get($url)->assertOk();
            $counted = $queries;
            $this->assertCount($rows, $this->document($response)->querySelectorAll($rowSelector), $url);

            return $counted;
        };

        $listSmall = $count($small, route('miners.index'), '[data-miner-row]', 1);
        $listLarge = $count($large, route('miners.index'), '[data-miner-row]', 25);
        $this->assertGreaterThan(0, $listSmall, 'The listener sees the queries.');
        $this->assertSame($listSmall, $listLarge, 'Miner list: 1 miner vs 25 miners.');

        $pageSmall = $count($small, route('miners.show', $smallMiner), '[data-history-row]', 1);
        $pageLarge = $count($large, route('miners.show', $busyMiner), '[data-history-row]', 25);
        $this->assertGreaterThan(0, $pageSmall);
        $this->assertSame($pageSmall, $pageLarge, 'Miner page: 1 entry vs 100 entries.');
    }

    /**
     * The history index (miner_id, id) exists, and SQLite uses it for a miner's newest-first page
     * without a temporary sort; likewise (user_id, id) on miners for the list.
     */
    #[Group('req-nfr7')]
    #[Group('performance')]
    public function test_nfr7_history_index_exists_and_is_used(): void
    {
        $indexes = array_map(static fn (array $index): array => $index['columns'], Schema::getIndexes('pool_change_logs'));
        $this->assertContains(['miner_id', 'id'], $indexes);

        $plans = [
            'history' => ['select * from "pool_change_logs" where "miner_id" = ? order by "id" desc limit 25 offset 0', 'pool_change_logs_miner_id_id_index'],
            'list' => ['select * from "miners" where "user_id" = ? order by "id" desc limit 25 offset 0', 'miners_user_id_id_index'],
        ];

        foreach ($plans as $label => [$sql, $index]) {
            $plan = implode("\n", array_map(
                static fn ($row): string => (string) $row->detail,
                DB::select('EXPLAIN QUERY PLAN '.$sql, [1]),
            ));

            $this->assertStringContainsString($index, $plan, "{$label}: {$plan}");
            $this->assertStringNotContainsString('TEMP B-TREE', $plan, "{$label}: no temporary sort");
        }
    }

    private function assertPage(TestResponse $response, string $rowSelector, string $label): void
    {
        $response->assertOk();
        $this->assertCount(25, $this->document($response)->querySelectorAll($rowSelector), $label.': 25 rows shown');
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
