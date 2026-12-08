<?php

namespace Tests\Feature\MinersSmoke;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use Database\Factories\MinerFactory;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 8: the miner page shows the miner and its pool change history, newest first (6.6). The
 * entries are made with the factory here; task 9 writes real ones through the pool change Action.
 */
final class MinerHistoryTest extends TestCase
{
    use RefreshDatabase;

    #[Group('req-6.6')]
    public function test_6_6_the_owner_sees_the_miner_and_its_history_newest_first(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
        $this->assertSame('UTC', config('app.timezone'));

        $user = User::factory()->create();
        $miner = Miner::factory()->for($user)->create([
            'name' => 'Rack A, rig 1',
            'ip_address' => '2001:db8::10',
            'pool_url' => MinerFactory::poolUrl(3),
            'worker_name' => 'rack-a.rig1',
        ]);
        $other = Miner::factory()->for($user)->create();

        // Three changes at T, T+1 min and T+2 min, written in time order as real ones are.
        $entries = [
            ['at' => '2026-12-07 10:00:00', 'old' => MinerFactory::poolUrl(0), 'new' => MinerFactory::poolUrl(1), 'ip' => '203.0.113.1'],
            ['at' => '2026-12-07 10:01:00', 'old' => MinerFactory::poolUrl(1), 'new' => MinerFactory::poolUrl(2), 'ip' => '203.0.113.2'],
            ['at' => '2026-12-07 10:02:00', 'old' => MinerFactory::poolUrl(2), 'new' => MinerFactory::poolUrl(3), 'ip' => '203.0.113.3'],
        ];

        foreach ($entries as $entry) {
            PoolChangeLog::factory()->forMiner($miner)->create([
                'old_pool_url' => $entry['old'],
                'new_pool_url' => $entry['new'],
                'ip_address' => $entry['ip'],
                'created_at' => Carbon::parse($entry['at'], 'UTC'),
            ]);
        }

        PoolChangeLog::factory()->forMiner($other)->create([
            'old_pool_url' => MinerFactory::poolUrl(700),
            'new_pool_url' => MinerFactory::poolUrl(701),
            'ip_address' => '198.51.100.99',
        ]);

        $response = $this->actingAs($user)->get(route('miners.show', $miner))->assertOk();
        $document = $this->document($response);

        // The miner's details.
        $details = (string) $document->querySelector('[data-miner-details]')?->textContent;
        foreach (['Rack A, rig 1', '2001:db8::10', MinerFactory::poolUrl(3), 'rack-a.rig1'] as $text) {
            $this->assertStringContainsString($text, $details);
        }

        // The history: time (UTC), old URL, new URL and IP, newest first.
        $rows = $document->querySelectorAll('[data-pool-history] [data-history-row]');
        $this->assertCount(3, $rows);

        $cells = [];
        foreach ($rows as $row) {
            $cells[] = array_map(
                static fn ($cell): string => trim((string) $cell->textContent),
                iterator_to_array($row->querySelectorAll('td')),
            );
        }

        $this->assertSame([
            ['2026-12-07 10:02:00', MinerFactory::poolUrl(2), MinerFactory::poolUrl(3), '203.0.113.3'],
            ['2026-12-07 10:01:00', MinerFactory::poolUrl(1), MinerFactory::poolUrl(2), '203.0.113.2'],
            ['2026-12-07 10:00:00', MinerFactory::poolUrl(0), MinerFactory::poolUrl(1), '203.0.113.1'],
        ], $cells);

        $this->assertSame('2026-12-07T10:02:00Z', $rows->item(0)?->querySelector('time')?->getAttribute('datetime'));
        $this->assertStringContainsString('Time (UTC)', (string) $document->querySelector('[data-history-table] thead')?->textContent);

        // Another miner's entries are not shown.
        $response->assertDontSee(MinerFactory::poolUrl(700), false);
        $response->assertDontSee('198.51.100.99', false);

        // Pool URLs are text, never links; the history block holds no form (6.4).
        foreach ($document->querySelectorAll('a[href]') as $link) {
            $this->assertStringNotContainsString('stratum', (string) $link->getAttribute('href'));
        }
        $this->assertCount(0, $document->querySelectorAll('[data-pool-history] form, [data-pool-history] input, [data-pool-history] button'));
    }

    #[Group('req-6.6')]
    public function test_6_6_entries_with_the_same_time_are_ordered_by_id_newest_first(): void
    {
        $this->freezeTime();
        $miner = Miner::factory()->create();

        $ids = PoolChangeLog::factory()->forMiner($miner)->count(3)->create(['created_at' => now()])->pluck('id')->all();

        $response = $this->actingAs(User::query()->findOrFail($miner->user_id))->get(route('miners.show', $miner))->assertOk();

        $this->assertSame(array_map('strval', array_reverse($ids)), $this->historyIds($response));
    }

    #[Group('req-6.6')]
    public function test_6_6_the_history_is_paginated_by_25_with_its_own_page_parameter(): void
    {
        $miner = Miner::factory()->create();
        $owner = User::query()->findOrFail($miner->user_id);
        $ids = PoolChangeLog::factory()->forMiner($miner)->count(26)->create()->pluck('id')->sortDesc()->values()
            ->map(fn (int $id): string => (string) $id)->all();

        $page1 = $this->actingAs($owner)->get(route('miners.show', $miner))->assertOk();
        $this->assertSame(array_slice($ids, 0, 25), $this->historyIds($page1));

        $next = $this->document($page1)->querySelector('[data-pool-history] [data-pagination] a[rel="next"]')?->getAttribute('href');
        $this->assertSame(route('miners.show', ['miner' => $miner, 'history_page' => 2]), $next);

        $this->assertSame([$ids[25]], $this->historyIds($this->get((string) $next)->assertOk()));
    }

    #[Group('req-6.6')]
    public function test_6_6_a_miner_without_changes_says_so(): void
    {
        $miner = Miner::factory()->create();

        $document = $this->document(
            $this->actingAs(User::query()->findOrFail($miner->user_id))->get(route('miners.show', $miner))->assertOk()
        );

        $this->assertNotNull($document->querySelector('[data-pool-history] [data-history-empty]'));
        $this->assertNull($document->querySelector('[data-history-table]'));
    }

    /** @return list<string> */
    private function historyIds(TestResponse $response): array
    {
        $ids = [];

        foreach ($this->document($response)->querySelectorAll('[data-history-row]') as $row) {
            $ids[] = (string) $row->getAttribute('data-history-id');
        }

        return $ids;
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
