<?php

namespace Tests\Feature\Audit;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Finder\Finder;
use Tests\Support\RouteInventory;
use Tests\TestCase;
use Throwable;

/**
 * Requirement 6.4: no way to edit or delete an audit entry, and every attempt through application
 * code fails (task 13c; design "Testing strategy" TS5 6.4 (a) and (b), "Traceability table" row
 * 6.4, "Data model" > pool_change_logs, ADR-9, ADR-10, threat TH20).
 *
 * (a) No route offers it: the reviewed list of PUT, PATCH and DELETE routes, no route about the
 *     log, only the pool change Action writes to it (and only inserts), and the miner page's
 *     history block holds no form or control.
 * (b) Each attempt through the model, the query builder or raw SQL throws with the append-only
 *     message and leaves the raw row unchanged.
 * (c) The RESTRICT foreign keys: deleting a miner or a user that entries point to is refused.
 */
final class AuditImmutabilityTest extends TestCase
{
    use InteractsWithAuditLog;
    use RefreshDatabase;

    private const TAMPERED_URL = 'stratum+tcp://evil.example.com:3333';

    /**
     * Every PUT, PATCH and DELETE route, reviewed: neither edits nor deletes an audit entry. A new
     * one fails this test until it is reviewed and added here.
     *   - miners.pool-url.update: the pool change; it only ever inserts an entry (checked below).
     *   - two-factor.disable: Fortify; it changes the user's own 2FA columns only.
     */
    private const REVIEWED_PUT_PATCH_DELETE_ROUTES = [
        'DELETE user/two-factor-authentication (two-factor.disable)',
        'PATCH miners/{miner}/pool-url (miners.pool-url.update)',
    ];

    /**
     * The application files that name the audit log, reviewed: none updates or deletes an entry.
     */
    private const REVIEWED_AUDIT_LOG_CODE = [
        'Actions/ChangeMinerPoolUrl.php', // inserts one entry per change (6.1)
        'Http/Controllers/MinerController.php', // reads a miner's history (6.6)
        'Models/Miner.php', // the poolChangeLogs() relation
        'Models/PoolChangeLog.php', // the model, which refuses updates and deletes
    ];

    protected function setUp(): void
    {
        parent::setUp();

        fake()->seed(20261207);
        config(['app.debug' => false]);

        $this->freezeTime();
        $this->travelTo(Carbon::parse('2026-12-07 10:15:30', 'UTC'));
    }

    /** 6.4 (a): no route, form or code path edits or deletes an entry. */
    #[Group('req-6.4')]
    public function test_6_4_no_route_edits_or_deletes_entries(): void
    {
        // The reviewed PUT, PATCH and DELETE routes, exactly.
        $editing = RouteInventory::routes()
            ->filter(fn (Route $route): bool => array_intersect(['PUT', 'PATCH', 'DELETE'], $route->methods()) !== [])
            ->map(fn (Route $route): string => RouteInventory::describe($route))
            ->sort()->values()->all();
        $this->assertSame(self::REVIEWED_PUT_PATCH_DELETE_ROUTES, $editing);

        // No route of any method is about the log itself.
        $aboutTheLog = RouteInventory::routes()
            ->filter(fn (Route $route): bool => preg_match('/audit|histor|change-?log|pool_change/i', $route->uri().' '.$route->getName().' '.$route->getActionName()) === 1)
            ->map(fn (Route $route): string => RouteInventory::describe($route))
            ->values()->all();
        $this->assertSame([], $aboutTheLog);

        // Only the reviewed files name the log, and none of them updates or deletes through it.
        $files = [];
        foreach ((new Finder)->files()->in([app_path(), base_path('routes')])->name('*.php')->sortByName() as $file) {
            $code = (string) file_get_contents($file->getPathname());

            if (preg_match('/PoolChangeLog|pool_change_logs|poolChangeLogs/', $code) === 1) {
                $files[] = str_replace('\\', '/', $file->getRelativePathname());
                $this->assertDoesNotMatchRegularExpression(
                    '/(PoolChangeLog::|pool_change_logs\'\)|poolChangeLogs\(\))[^;]*->(update|delete|forceDelete|truncate|upsert|updateOrInsert|increment|decrement)\s*\(/s',
                    $code,
                    $file->getRelativePathname().' must not update or delete entries.',
                );
            }
        }
        sort($files);
        $this->assertSame(self::REVIEWED_AUDIT_LOG_CODE, $files);

        // The one route that writes to the log only inserts: earlier entries stay as they were.
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => 'stratum+tcp://pool-30.example.com:3333']);
        PoolChangeLog::factory()->forMiner($miner)->count(30)->sequence(fn ($s): array => [
            'old_pool_url' => 'stratum+tcp://pool-'.$s->index.'.example.com:3333',
            'new_pool_url' => 'stratum+tcp://pool-'.($s->index + 1).'.example.com:3333',
            'created_at' => Carbon::parse('2026-12-01 00:00:00', 'UTC')->addMinutes($s->index),
        ])->create();
        $before = $this->rawEntries();

        $this->changePoolUrl($owner, $miner, 'stratum+tcp://pool-31.example.com:3333', '203.0.113.7')
            ->assertRedirect(route('miners.show', $miner));
        $after = $this->rawEntries();
        $this->assertCount(31, $after);
        $this->assertSame($before, array_slice($after, 0, 30), 'A pool change adds an entry and changes none.');

        // The miner page's history block, on both pages: entries are shown, with no form or
        // control. Its only links are the history pages.
        foreach ([1, 2] as $page) {
            $url = route('miners.show', ['miner' => $miner, 'history_page' => $page]);
            $document = $this->document($this->actingAs($owner)->get($url)->assertOk());
            $history = $document->querySelector('[data-pool-history]');
            $this->assertNotNull($history, "page {$page}: history block");

            $this->assertGreaterThan(0, $history->querySelectorAll('[data-history-row]')->length, "page {$page}: entries shown");
            $this->assertCount(0, $history->querySelectorAll('form, input, button, select, textarea, [contenteditable], [formaction]'), "page {$page}: no form or control");

            foreach ($history->querySelectorAll('a[href]') as $link) {
                $href = (string) $link->getAttribute('href');
                $this->assertMatchesRegularExpression('/\?history_page=\d+\z/', $href, "page {$page}: only pagination links");
                $this->assertStringStartsWith(route('miners.show', $miner), $href);
            }

            // The page's forms: the pool change form and sign-out, nothing that targets an entry.
            $actions = [];
            foreach ($document->querySelectorAll('form') as $form) {
                $actions[] = (string) $form->getAttribute('action');
            }
            sort($actions);
            $expected = [route('logout'), route('miners.pool-url.update', $miner)];
            sort($expected);
            $this->assertSame($expected, $actions, "page {$page}: forms");
        }
    }

    /**
     * @return array<string, array{Closure(PoolChangeLog): mixed}>
     */
    public static function attempts(): array
    {
        $tampered = self::TAMPERED_URL;

        return [
            'model update()' => [fn (PoolChangeLog $log) => $log->update(['new_pool_url' => $tampered])],
            'attribute change and save()' => [function (PoolChangeLog $log) use ($tampered) {
                $log->new_pool_url = $tampered;

                return $log->save();
            }],
            'saveQuietly() without model events' => [function (PoolChangeLog $log) use ($tampered) {
                $log->new_pool_url = $tampered;

                return $log->saveQuietly();
            }],
            'update() inside withoutEvents()' => [fn (PoolChangeLog $log) => PoolChangeLog::withoutEvents(fn () => $log->update(['ip_address' => '198.51.100.66']))],
            'model increment()' => [fn (PoolChangeLog $log) => $log->increment('miner_id')],
            'model delete()' => [fn (PoolChangeLog $log) => $log->delete()],
            'deleteQuietly() without model events' => [fn (PoolChangeLog $log) => $log->deleteQuietly()],
            'forceDelete()' => [fn (PoolChangeLog $log) => $log->forceDelete()],
            'PoolChangeLog::destroy()' => [fn (PoolChangeLog $log) => PoolChangeLog::destroy($log->id)],
            'PoolChangeLog::whereKey()->update()' => [fn (PoolChangeLog $log) => PoolChangeLog::whereKey($log->id)->update(['new_pool_url' => $tampered])],
            'PoolChangeLog::whereKey()->delete()' => [fn (PoolChangeLog $log) => PoolChangeLog::whereKey($log->id)->delete()],
            'PoolChangeLog::query()->truncate()' => [fn () => PoolChangeLog::query()->truncate()],
            'relation update through the miner' => [fn (PoolChangeLog $log) => Miner::query()->findOrFail($log->miner_id)->poolChangeLogs()->update(['ip_address' => '198.51.100.66'])],
            'relation delete through the miner' => [fn (PoolChangeLog $log) => Miner::query()->findOrFail($log->miner_id)->poolChangeLogs()->delete()],
            'DB::table()->update()' => [fn () => DB::table('pool_change_logs')->update(['ip_address' => '198.51.100.66'])],
            'DB::table()->delete()' => [fn () => DB::table('pool_change_logs')->delete()],
            'DB::table()->truncate()' => [fn () => DB::table('pool_change_logs')->truncate()],
            'DB::table()->updateOrInsert() of an existing entry' => [fn (PoolChangeLog $log) => DB::table('pool_change_logs')->updateOrInsert(['id' => $log->id], ['new_pool_url' => $tampered])],
            'DB::table()->upsert() of an existing id' => [fn (PoolChangeLog $log) => DB::table('pool_change_logs')->upsert([self::tamperedCopy($log)], ['id'], ['new_pool_url'])],
            'raw UPDATE' => [fn () => DB::update("UPDATE pool_change_logs SET created_at = '2000-01-01 00:00:00'")],
            'raw DELETE' => [fn () => DB::delete('DELETE FROM pool_change_logs')],
            'raw REPLACE INTO with an existing id' => [fn (PoolChangeLog $log) => self::rawInsert('REPLACE', self::tamperedCopy($log))],
            'raw INSERT OR REPLACE with an existing id' => [fn (PoolChangeLog $log) => self::rawInsert('INSERT OR REPLACE', self::tamperedCopy($log))],
        ];
    }

    /**
     * 6.4 (b): each attempt throws with the append-only message (from the model guard or the
     * database trigger), and the raw row is exactly as it was.
     *
     * @param  Closure(PoolChangeLog): mixed  $attempt
     */
    #[DataProvider('attempts')]
    #[Group('req-6.4')]
    public function test_6_4_update_or_delete_through_code_fails(Closure $attempt): void
    {
        $log = PoolChangeLog::factory()->create(['created_at' => '2026-12-07 10:15:30']);
        $before = $this->rawEntries();
        $this->assertCount(1, $before);

        $thrown = null;
        try {
            $attempt($log);
        } catch (Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'The attempt must throw.');
        $this->assertStringContainsString(PoolChangeLog::APPEND_ONLY, $thrown->getMessage());
        $this->assertSame($before, $this->rawEntries(), 'The entry is unchanged and still there.');
    }

    /**
     * 6.4 (c): the RESTRICT foreign keys. A miner with entries cannot be deleted, nor can a user
     * who made entries, even one who owns no miner (so miners.user_id is not what refuses it).
     * Controls: a miner and a user without entries can be deleted.
     */
    #[Group('req-6.4')]
    public function test_6_4_deleting_a_miner_or_user_with_entries_is_refused(): void
    {
        $owner = User::factory()->create();
        $actor = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create();
        PoolChangeLog::factory()->forMiner($miner)->create(['user_id' => $actor->id]);
        $this->assertSame(0, DB::table('miners')->where('user_id', $actor->id)->count(), 'The actor owns no miner.');
        $before = $this->rawEntries();

        $attempts = [
            'miner, query builder' => fn () => DB::table('miners')->where('id', $miner->id)->delete(),
            'miner, model' => fn () => $miner->delete(),
            'actor, query builder' => fn () => DB::table('users')->where('id', $actor->id)->delete(),
            'actor, model' => fn () => $actor->delete(),
        ];

        foreach ($attempts as $label => $attempt) {
            $this->assertThrows($attempt, QueryException::class, 'FOREIGN KEY constraint failed');
            $this->assertSame($before, $this->rawEntries(), "{$label}: the entries are unchanged.");
        }

        $this->assertTrue(DB::table('miners')->where('id', $miner->id)->exists());
        $this->assertTrue(DB::table('users')->where('id', $actor->id)->exists());

        // Controls: without entries, the same deletes go through.
        $freeMiner = Miner::factory()->for($owner)->create();
        $freeUser = User::factory()->create();
        $this->assertSame(1, DB::table('miners')->where('id', $freeMiner->id)->delete());
        $this->assertSame(1, DB::table('users')->where('id', $freeUser->id)->delete());
    }

    /** @return array<string, mixed> the entry's own row with another new pool URL */
    private static function tamperedCopy(PoolChangeLog $log): array
    {
        return [
            'id' => $log->id,
            'miner_id' => $log->miner_id,
            'user_id' => $log->user_id,
            'old_pool_url' => $log->old_pool_url,
            'new_pool_url' => self::TAMPERED_URL,
            'ip_address' => $log->ip_address,
            'created_at' => '2026-12-07 10:00:00',
        ];
    }

    /**
     * @param  'REPLACE'|'INSERT OR REPLACE'  $verb
     * @param  array<string, mixed>  $row
     */
    private static function rawInsert(string $verb, array $row): bool
    {
        $columns = array_keys($row);

        return DB::insert(
            $verb.' INTO pool_change_logs ('.implode(', ', $columns).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')',
            array_values($row),
        );
    }
}
