<?php

namespace Tests\Feature\Audit;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirement 6.1, 6.2, 6.3, 6.5 and 6.6: every saved pool change writes one complete audit entry,
 * the change and its entry are saved together or not at all, rejected requests write nothing, the
 * recorded IP is the connecting client's, and the owner sees the history newest first (task 13c;
 * design "Testing strategy" TS5, "Traceability table" rows 6.1-6.6, "Data model" >
 * pool_change_logs, ADR-9, ADR-10, threat TH20).
 *
 * Every change goes through the real HTTP route and the ChangeMinerPoolUrl Action; assertions read
 * the raw rows. Time is frozen; each signed-in user sends at most 5 pool change requests per
 * frozen minute (4.8), so a 429 can never pass for a rejection, and every case asserts its exact
 * status.
 */
final class PoolChangeAuditTest extends TestCase
{
    use InteractsWithAuditLog;
    use RefreshDatabase;

    /** RFC 5737 documentation addresses. */
    private const CLIENT_IP = '203.0.113.7';

    private const PROXY_LIKE_IP = '198.51.100.20';

    private const SPOOFED_IP = '203.0.113.99';

    private const T = '2026-12-07 10:15:30';

    private const CHANGED = 'Pool URL changed.';

    private const UNCHANGED = 'The pool URL is the same as before. Nothing changed.';

    protected function setUp(): void
    {
        parent::setUp();

        fake()->seed(20261207);
        config(['app.debug' => false]);

        $this->freezeTime();
        $this->travelTo(Carbon::parse(self::T, 'UTC'));
    }

    private static function url(int $n): string
    {
        return 'stratum+tcp://pool-'.$n.'.example.com:3333';
    }

    /**
     * 6.1: one valid change writes exactly one new entry holding the acting user, the miner, the old
     * and the new (canonical) pool URL, the client IP and the frozen time in UTC, as stored. Fields
     * sent along that name another user, miner, IP or time are ignored.
     */
    #[Group('req-6.1')]
    public function test_6_1_saved_change_writes_one_complete_entry(): void
    {
        $this->assertSame('UTC', config('app.timezone'));

        $owner = User::factory()->create();
        $other = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => self::url(1)]);
        $othersMiner = Miner::factory()->for($other)->create();
        // Earlier entries, so "one new entry" is told apart from "one entry".
        PoolChangeLog::factory()->forMiner($miner)->create(['created_at' => '2026-12-06 09:00:00']);
        PoolChangeLog::factory()->forMiner($othersMiner)->create(['created_at' => '2026-12-06 09:00:00']);
        $before = $this->rawEntries();
        $lastId = (int) DB::table('pool_change_logs')->max('id');

        $this->changePoolUrl($owner, $miner, 'STRATUM+TCP://Pool-2.Example.COM:3333/', self::CLIENT_IP, [
            'user_id' => $other->id,
            'miner_id' => $othersMiner->id,
            'ip_address' => '192.0.2.99',
            'old_pool_url' => 'stratum+tcp://forged.example.com:3333',
            'created_at' => '2000-01-01 00:00:00',
        ])
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHas('status', self::CHANGED);

        $new = DB::table('pool_change_logs')->where('id', '>', $lastId)->get()->map(fn ($row): array => (array) $row)->all();
        $this->assertCount(1, $new, 'Exactly one new entry.');
        $this->assertSame([
            'id' => $new[0]['id'],
            'miner_id' => $miner->id,
            'user_id' => $owner->id,
            'old_pool_url' => self::url(1),
            'new_pool_url' => self::url(2),
            'ip_address' => self::CLIENT_IP,
            'created_at' => self::T,
        ], $new[0], 'The raw row, column by column; created_at is the frozen UTC time.');

        $this->assertSame(self::url(2), $this->rawPoolUrl($miner));
        $this->assertSame($before, array_slice($this->rawEntries(), 0, 2), 'Earlier entries are untouched.');
    }

    /**
     * 6.2 (a): the audit insert fails (a trigger injected at the database layer) -> a generic 5xx
     * page, the raw pool URL unchanged and no entry, for an HTML and a JSON client. Control: the
     * same request without the trigger saves both.
     */
    #[Group('req-6.2')]
    public function test_6_2_failed_audit_insert_rolls_back_pool_change(): void
    {
        $this->assertNeitherIsSavedWhenInjected(
            "CREATE TRIGGER t_fail BEFORE INSERT ON pool_change_logs BEGIN SELECT RAISE(ABORT, 'injected failure'); END"
        );
    }

    /** 6.2 (b): the miner update fails -> no audit entry, the miner unchanged. Control as in (a). */
    #[Group('req-6.2')]
    public function test_6_2_failed_pool_update_writes_no_audit_entry(): void
    {
        $this->assertNeitherIsSavedWhenInjected(
            "CREATE TRIGGER t_fail BEFORE UPDATE OF pool_url ON miners BEGIN SELECT RAISE(ABORT, 'injected failure'); END"
        );
    }

    /** @return array<string, array{string}> */
    public static function rejections(): array
    {
        return [
            'invalid URL (validation error)' => ['invalid'],
            'missing pool_url (validation error)' => ['missing'],
            'pool_url sent as an array (validation error)' => ['array'],
            "another user's miner" => ['foreign'],
            'missing miner' => ['missing-miner'],
            'not signed in' => ['guest'],
            'not signed in, JSON' => ['guest-json'],
            'rate limited: 6th request after 5 unchanged ones' => ['rate-limited'],
            'unchanged URL, same text' => ['unchanged'],
            'unchanged URL, other case and trailing slash' => ['unchanged-canonical'],
        ];
    }

    /**
     * 6.3: no rejected request writes an audit entry, and none changes an existing one. Each case
     * asserts its own status. Control: a minute later the owner's valid change writes one entry,
     * so the refusal was what kept the log unchanged.
     */
    #[DataProvider('rejections')]
    #[Group('req-6.3')]
    public function test_6_3_rejected_change_writes_no_entry(string $case): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => self::url(1)]);
        PoolChangeLog::factory()->forMiner($miner)->create(['created_at' => '2026-12-06 09:00:00']);
        $before = $this->rawEntries();
        $minerBefore = $this->rawMiner($miner);
        $show = route('miners.show', $miner);

        match ($case) {
            'invalid' => $this->changePoolUrl($owner, $miner, 'http://pool.example.com:3333', self::CLIENT_IP)
                ->assertRedirect($show)->assertSessionHasErrors('pool_url'),
            'missing' => $this->actingAs($owner)->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP])->from($show)
                ->patch(route('miners.pool-url.update', $miner), [])
                ->assertRedirect($show)->assertSessionHasErrors('pool_url'),
            'array' => $this->changePoolUrl($owner, $miner, [self::url(2)], self::CLIENT_IP)
                ->assertRedirect($show)->assertSessionHasErrors('pool_url'),
            'foreign' => $this->changePoolUrl($intruder, $miner, self::url(2), self::CLIENT_IP)->assertNotFound(),
            'missing-miner' => $this->changePoolUrl($owner, $miner->id + 1000, self::url(2), self::CLIENT_IP)->assertNotFound(),
            'guest' => $this->changePoolUrl(null, $miner, self::url(2), self::CLIENT_IP)->assertRedirect('/login'),
            'guest-json' => $this->changePoolUrl(null, $miner, self::url(2), self::CLIENT_IP, json: true)->assertUnauthorized(),
            'rate-limited' => $this->sixthRequestIsRateLimited($owner, $miner),
            'unchanged' => $this->changePoolUrl($owner, $miner, self::url(1), self::CLIENT_IP)
                ->assertRedirect($show)->assertSessionHas('status', self::UNCHANGED),
            'unchanged-canonical' => $this->changePoolUrl($owner, $miner, 'STRATUM+TCP://POOL-1.EXAMPLE.COM:3333/', self::CLIENT_IP)
                ->assertRedirect($show)->assertSessionHas('status', self::UNCHANGED),
        };

        $this->assertSame($before, $this->rawEntries(), 'No entry written, none changed.');
        $this->assertSame($minerBefore, $this->rawMiner($miner), 'The miner is unchanged.');

        if (in_array($case, ['guest', 'guest-json'], true)) {
            $this->assertGuest();
        }

        // Control: the owner's valid change, past the rate-limit window, writes one entry.
        $this->travel(61)->seconds();
        $this->changePoolUrl($owner, $miner, self::url(2), self::CLIENT_IP)
            ->assertRedirect($show)
            ->assertSessionHas('status', self::CHANGED);
        $this->assertSame(count($before) + 1, $this->auditCount());
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function forwardingHeaders(): array
    {
        return [
            'X-Forwarded-For' => [self::PROXY_LIKE_IP, ['X-Forwarded-For' => self::SPOOFED_IP]],
            'X-Forwarded-For list' => [self::PROXY_LIKE_IP, ['X-Forwarded-For' => self::SPOOFED_IP.', 10.0.0.1']],
            'X-Real-IP' => [self::PROXY_LIKE_IP, ['X-Real-IP' => self::SPOOFED_IP]],
            'Forwarded for=' => [self::PROXY_LIKE_IP, ['Forwarded' => 'for='.self::SPOOFED_IP]],
            'Forwarded with quotes, proto and by' => [self::PROXY_LIKE_IP, ['Forwarded' => 'for="'.self::SPOOFED_IP.'";proto=https;by=10.0.0.1']],
            'every forwarding header at once' => [self::PROXY_LIKE_IP, [
                'X-Forwarded-For' => self::SPOOFED_IP,
                'X-Forwarded-Host' => 'evil.example.net',
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Port' => '443',
                'X-Real-IP' => self::SPOOFED_IP,
                'Forwarded' => 'for='.self::SPOOFED_IP,
                'Client-IP' => self::SPOOFED_IP,
            ]],
            // No address range is implicitly trusted: loopback and private peers are not proxies.
            'X-Forwarded-For from loopback' => ['127.0.0.1', ['X-Forwarded-For' => self::SPOOFED_IP]],
            'X-Forwarded-For from a private address' => ['10.0.0.5', ['X-Forwarded-For' => self::SPOOFED_IP]],
            'X-Forwarded-For from an IPv6 client' => ['2001:db8::20', ['X-Forwarded-For' => self::SPOOFED_IP]],
        ];
    }

    /**
     * 6.5: no proxy is trusted (design TD8, TS9 item 12), so forwarding headers never change the
     * recorded address: the entry holds the connecting client's address, REMOTE_ADDR. Control: the
     * same request without the headers records the same address.
     *
     * @param  array<string, string>  $headers
     */
    #[DataProvider('forwardingHeaders')]
    #[Group('req-6.5')]
    public function test_6_5_untrusted_forwarded_headers_ignored(string $remoteAddr, array $headers): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => self::url(1)]);

        $this->changePoolUrl($owner, $miner, self::url(2), $remoteAddr, headers: $headers)
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHas('status', self::CHANGED);
        $this->changePoolUrl($owner, $miner, self::url(3), $remoteAddr, headers: $headers, json: true)
            ->assertRedirect(route('miners.show', $miner));

        // Control without any forwarding header.
        $this->changePoolUrl($owner, $miner, self::url(4), $remoteAddr)
            ->assertRedirect(route('miners.show', $miner));

        $this->assertSame(
            [$remoteAddr, $remoteAddr, $remoteAddr],
            DB::table('pool_change_logs')->where('miner_id', $miner->id)->orderBy('id')->pluck('ip_address')->all(),
        );
        $this->assertSame(0, DB::table('pool_change_logs')->where('ip_address', 'like', '%'.self::SPOOFED_IP.'%')->count());
    }

    /**
     * 6.6: three real changes at T, T+1 min and T+2 min, from three addresses. The owner's miner
     * page lists them newest first with time (UTC), old URL, new URL and IP; another miner's entry
     * is not shown.
     */
    #[Group('req-6.6')]
    public function test_6_6_owner_sees_history_newest_first(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => self::url(0)]);
        $otherMiner = Miner::factory()->for($owner)->create(['pool_url' => self::url(700)]);

        $changes = [
            ['2026-12-07 10:15:30', self::url(0), self::url(1), '203.0.113.1'],
            ['2026-12-07 10:16:30', self::url(1), self::url(2), '203.0.113.2'],
            ['2026-12-07 10:17:30', self::url(2), self::url(3), '2001:db8::3'],
        ];

        foreach ($changes as $i => [, , $new, $ip]) {
            if ($i > 0) {
                $this->travel(1)->minutes();
            }

            $this->changePoolUrl($owner, $miner, $new, $ip)->assertRedirect(route('miners.show', $miner));
        }

        $this->travel(1)->minutes();
        $this->changePoolUrl($owner, $otherMiner, self::url(701), '198.51.100.99')->assertRedirect(route('miners.show', $otherMiner));

        $response = $this->actingAs($owner)->get(route('miners.show', $miner))->assertOk();

        $expected = array_reverse($changes);
        $response->assertSeeInOrder(array_merge(...$expected), false);

        $rows = $this->document($response)->querySelectorAll('[data-pool-history] [data-history-table] [data-history-row]');
        $this->assertCount(3, $rows);

        $cells = [];
        $datetimes = [];
        foreach ($rows as $row) {
            $cells[] = array_map(static fn ($cell): string => trim((string) $cell->textContent), iterator_to_array($row->querySelectorAll('td')));
            $datetimes[] = $row->querySelector('time')?->getAttribute('datetime');
        }

        $this->assertSame($expected, $cells, 'Time, old URL, new URL and IP, newest first.');
        $this->assertSame(['2026-12-07T10:17:30Z', '2026-12-07T10:16:30Z', '2026-12-07T10:15:30Z'], $datetimes);
        $this->assertStringContainsString('Time (UTC)', (string) $this->document($response)->querySelector('[data-history-table] thead')?->textContent);

        // The other miner's entry is not on this page.
        $response->assertDontSee(self::url(701), false);
        $response->assertDontSee('198.51.100.99', false);
    }

    /** 6.6 extra: changes saved within the same second are shown by id, newest first. */
    #[Group('req-6.6')]
    public function test_6_6_entries_with_the_same_time_are_ordered_by_id_newest_first(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => self::url(0)]);

        foreach ([1, 2, 3] as $n) {
            $this->changePoolUrl($owner, $miner, self::url($n), self::CLIENT_IP)->assertRedirect(route('miners.show', $miner));
        }

        $stored = DB::table('pool_change_logs')->orderBy('id')->get(['id', 'new_pool_url', 'created_at']);
        $this->assertSame([self::T], $stored->pluck('created_at')->unique()->values()->all(), 'All three share one timestamp.');

        $rows = $this->document($this->actingAs($owner)->get(route('miners.show', $miner))->assertOk())
            ->querySelectorAll('[data-history-row]');

        $shown = [];
        foreach ($rows as $row) {
            $shown[] = [(int) $row->getAttribute('data-history-id'), trim((string) $row->querySelectorAll('td')->item(2)?->textContent)];
        }

        $this->assertSame(
            $stored->reverse()->map(fn ($row): array => [(int) $row->id, $row->new_pool_url])->values()->all(),
            $shown,
        );
        $this->assertSame([self::url(3), self::url(2), self::url(1)], array_column($shown, 1));
    }

    /**
     * 6.6 extra: 26 real changes. Page 1 shows the newest 25; page 2 (history_page=2) the oldest
     * one; nothing is lost or repeated between the pages.
     */
    #[Group('req-6.6')]
    public function test_6_6_history_is_paginated_by_25(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => self::url(0)]);

        for ($n = 1; $n <= 26; $n++) {
            $this->travel(1)->minutes();
            $this->changePoolUrl($owner, $miner, self::url($n), self::CLIENT_IP)->assertRedirect(route('miners.show', $miner));
        }

        $this->assertSame(26, $this->auditCount());

        $page1 = $this->actingAs($owner)->get(route('miners.show', $miner))->assertOk();
        $newOnPage1 = $this->newUrls($page1);
        $this->assertSame(array_map(self::url(...), range(26, 2)), $newOnPage1);

        $next = $this->document($page1)->querySelector('[data-pool-history] [data-pagination] a[rel="next"]')?->getAttribute('href');
        $this->assertSame(route('miners.show', ['miner' => $miner, 'history_page' => 2]), $next);

        $page2 = $this->get((string) $next)->assertOk();
        $this->assertSame([self::url(1)], $this->newUrls($page2));
        $this->assertNull($this->document($page2)->querySelector('[data-pool-history] [data-pagination] a[rel="next"]'));
    }

    /**
     * 6.2 in both directions: the injected trigger makes one of the two writes fail.
     */
    private function assertNeitherIsSavedWhenInjected(string $trigger): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => self::url(1)]);
        $before = $this->rawMiner($miner);

        DB::unprepared($trigger);
        // Later than the row's timestamps, so a miner write that slipped through would move updated_at.
        $this->travel(1)->minutes();

        $html = $this->changePoolUrl($owner, $miner, self::url(2), self::CLIENT_IP)
            ->assertStatus(500)
            ->assertSeeText('Something went wrong.');
        $this->assertGeneric($html);
        $this->assertSame($before, $this->rawMiner($miner), 'HTML: the miner row is unchanged.');
        $this->assertSame(0, $this->auditCount(), 'HTML: no audit entry.');
        $this->assertSame(1, DB::transactionLevel(), 'The Action\'s transaction was rolled back and closed.');

        $json = $this->changePoolUrl($owner, $miner, self::url(2), self::CLIENT_IP, json: true)
            ->assertStatus(500)
            ->assertExactJson(['message' => 'Server Error']);
        $this->assertGeneric($json);
        $this->assertSame($before, $this->rawMiner($miner), 'JSON: the miner row is unchanged.');
        $this->assertSame(0, $this->auditCount(), 'JSON: no audit entry.');

        // Control: without the injected failure, the same request saves both.
        DB::unprepared('DROP TRIGGER t_fail');
        $this->changePoolUrl($owner, $miner, self::url(2), self::CLIENT_IP)
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHas('status', self::CHANGED);
        $this->assertSame(self::url(2), $this->rawPoolUrl($miner));
        $this->assertSame(1, $this->auditCount());
    }

    /** The error response names nothing of the failure or the request. */
    private function assertGeneric(TestResponse $response): void
    {
        foreach (['injected failure', 'SQLSTATE', 'pool_change_logs', 'RAISE', self::url(2)] as $detail) {
            $this->assertStringNotContainsString($detail, (string) $response->getContent());
        }
    }

    /** 5 unchanged requests (accepted, nothing written), then a valid different URL gets 429. */
    private function sixthRequestIsRateLimited(User $owner, Miner $miner): TestResponse
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->changePoolUrl($owner, $miner, self::url(1), self::CLIENT_IP)
                ->assertRedirect(route('miners.show', $miner))
                ->assertSessionHas('status', self::UNCHANGED);
        }

        return $this->changePoolUrl($owner, $miner, self::url(2), self::CLIENT_IP)->assertStatus(429);
    }

    /** @return list<string> the "new pool URL" column of the history rows shown */
    private function newUrls(TestResponse $response): array
    {
        $urls = [];

        foreach ($this->document($response)->querySelectorAll('[data-pool-history] [data-history-row]') as $row) {
            $urls[] = trim((string) $row->querySelectorAll('td')->item(2)?->textContent);
        }

        return $urls;
    }
}
