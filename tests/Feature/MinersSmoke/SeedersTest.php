<?php

namespace Tests\Feature\MinersSmoke;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use App\Support\PoolUrl;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\PerformanceSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 8: the seeders. They run in the production app image, which has no Faker, so they never
 * call fake() or a factory (checked here on the code without comments; the real run in the
 * production image is part of the task's verification). DemoSeeder prints a random password once;
 * PerformanceSeeder builds the NFR-7 data set; DatabaseSeeder seeds nothing.
 */
final class SeedersTest extends TestCase
{
    use RefreshDatabase;

    private const RESERVED_IP = '/\A(?:192\.0\.2\.|198\.51\.100\.|203\.0\.113\.|2001:db8:)/';

    #[Group('req-nfr7')]
    #[Group('req-nfr3')]
    public function test_nfr7_seeders_never_use_faker_or_model_factories(): void
    {
        $files = File::files(database_path('seeders'));
        $names = array_map(static fn ($file): string => $file->getFilename(), $files);
        sort($names);

        $this->assertSame(['DatabaseSeeder.php', 'DemoSeeder.php', 'PerformanceSeeder.php'], $names);

        foreach ($files as $file) {
            // The code only: comments may mention fake() to explain why it is not used.
            $code = php_strip_whitespace($file->getPathname());
            $this->assertNotSame('', $code);

            foreach (['/\bfake\s*\(/i', '/factory\s*\(/i', '/Factor(?:y|ies)\b/i', '/Faker/i'] as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $code, $file->getFilename());
            }
        }
    }

    #[Group('req-nfr3')]
    public function test_nfr3_the_default_seeder_creates_nothing(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('miners')->count());
    }

    #[Group('req-nfr3')]
    public function test_nfr3_demo_seeder_prints_a_random_password_once_and_stores_only_its_hash(): void
    {
        $this->assertSame(0, Artisan::call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]));
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/^  Password: ([A-Za-z0-9]{20})$/m', $output);
        preg_match('/^  Password: (\S+)$/m', $output, $match);
        $password = $match[1];

        $user = User::query()->where('email', DemoSeeder::EMAIL)->sole();
        $raw = (string) DB::table('users')->where('id', $user->id)->value('password');

        $this->assertTrue(Hash::check($password, $raw));
        $this->assertSame('argon2id', password_get_info($raw)['algoName']);
        $this->assertStringNotContainsString($password, $raw);
        $this->assertStringContainsString(DemoSeeder::EMAIL, $output);

        // A few miners with reserved values, stored canonical.
        $miners = Miner::query()->where('user_id', $user->id)->get();
        $this->assertCount(count(DemoSeeder::MINERS), $miners);

        foreach ($miners as $miner) {
            $this->assertMatchesRegularExpression(self::RESERVED_IP, $miner->ip_address);
            $this->assertSame(PoolUrl::parse($miner->pool_url)->value, $miner->pool_url);
            $this->assertStringEndsWith('.example.com', PoolUrl::parse($miner->pool_url)->host);
        }

        // A second run changes nothing and shows no password.
        $this->assertSame(0, Artisan::call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]));
        $again = Artisan::output();

        $this->assertStringContainsString('already exists', $again);
        $this->assertStringNotContainsString('Password:', $again);
        $this->assertSame($raw, DB::table('users')->where('id', $user->id)->value('password'));
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(count(DemoSeeder::MINERS), DB::table('miners')->count());

        // The account works: the miner list shows its miners.
        $document = $this->document($this->actingAs($user)->get(route('miners.index'))->assertOk());
        $this->assertCount(count(DemoSeeder::MINERS), $document->querySelectorAll('[data-miner-row]'));
    }

    #[Group('req-nfr7')]
    public function test_nfr7_performance_seeder_creates_100_miners_with_100_entries_each(): void
    {
        $this->assertSame(0, Artisan::call('db:seed', ['--class' => PerformanceSeeder::class, '--force' => true]));
        $output = Artisan::output();

        $user = User::query()->where('email', PerformanceSeeder::EMAIL)->sole();
        $this->assertStringContainsString('100 miners and 10000 pool change log entries', $output);
        $this->assertMatchesRegularExpression('/^  Password: [A-Za-z0-9]{20}$/m', $output);

        $this->assertSame(PerformanceSeeder::MINERS, $user->miners()->count());
        $this->assertSame(PerformanceSeeder::MINERS * PerformanceSeeder::LOGS_PER_MINER, PoolChangeLog::query()->where('user_id', $user->id)->count());

        $perMiner = DB::table('pool_change_logs')->select('miner_id', DB::raw('count(*) as entries'))->groupBy('miner_id')->pluck('entries')->map(fn ($n) => (int) $n);
        $this->assertCount(PerformanceSeeder::MINERS, $perMiner);
        $this->assertSame([PerformanceSeeder::LOGS_PER_MINER], $perMiner->unique()->values()->all());

        // Coherent rows: canonical URLs, the miner's URL is its newest entry's new URL, reserved IPs,
        // and IDs that grow with time, so newest first by ID is newest first by time.
        $miner = $user->miners()->orderBy('id')->firstOrFail();
        $newest = PoolChangeLog::query()->where('miner_id', $miner->id)->latest('id')->firstOrFail();
        $this->assertSame($newest->new_pool_url, $miner->pool_url);
        $this->assertSame(PoolUrl::parse($miner->pool_url)->value, $miner->pool_url);
        $this->assertMatchesRegularExpression(self::RESERVED_IP, $miner->ip_address);
        $this->assertMatchesRegularExpression(self::RESERVED_IP, $newest->ip_address);

        $times = DB::table('pool_change_logs')->orderBy('id')->pluck('created_at')->all();
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times);
        $this->assertTrue(CarbonImmutable::parse(end($times), 'UTC')->lessThanOrEqualTo(now()));

        // A second run changes nothing.
        $this->assertSame(0, Artisan::call('db:seed', ['--class' => PerformanceSeeder::class, '--force' => true]));
        $this->assertStringContainsString('already exists', Artisan::output());
        $this->assertSame(PerformanceSeeder::MINERS, DB::table('miners')->count());
        $this->assertSame(PerformanceSeeder::MINERS * PerformanceSeeder::LOGS_PER_MINER, DB::table('pool_change_logs')->count());

        // Both pages show 25 rows, with as many queries as for a user with one miner and one entry.
        $this->actingAs($user);
        DB::enableQueryLog();

        DB::flushQueryLog();
        $list = $this->get(route('miners.index'))->assertOk();
        $listQueries = count(DB::getQueryLog());
        $this->assertCount(25, $this->document($list)->querySelectorAll('[data-miner-row]'));

        DB::flushQueryLog();
        $page = $this->get(route('miners.show', $miner))->assertOk();
        $pageQueries = count(DB::getQueryLog());
        $this->assertCount(25, $this->document($page)->querySelectorAll('[data-history-row]'));

        $small = User::factory()->create();
        $smallMiner = Miner::factory()->for($small)->create();
        PoolChangeLog::factory()->forMiner($smallMiner)->create();
        $this->actingAs($small);

        DB::flushQueryLog();
        $this->get(route('miners.index'))->assertOk();
        $this->assertSame(count(DB::getQueryLog()), $listQueries, 'The list does not run more queries with more data.');

        DB::flushQueryLog();
        $this->get(route('miners.show', $smallMiner))->assertOk();
        $this->assertSame(count(DB::getQueryLog()), $pageQueries, 'The miner page does not run more queries with more data.');

        DB::disableQueryLog();
    }

    #[Group('req-nfr7')]
    public function test_nfr7_performance_seeder_can_seed_an_existing_user_for_a_test(): void
    {
        $user = User::factory()->create();

        $seeder = new PerformanceSeeder;
        $seeder->setContainer($this->app);
        $seeder->__invoke(['userId' => $user->id]);

        $this->assertSame(PerformanceSeeder::MINERS, $user->miners()->count());
        $this->assertSame(PerformanceSeeder::MINERS * PerformanceSeeder::LOGS_PER_MINER, DB::table('pool_change_logs')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('users')->count(), 'No other account is created.');
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
