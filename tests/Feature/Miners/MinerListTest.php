<?php

namespace Tests\Feature\Miners;

use App\Models\Miner;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirements 3.7-3.9 through GET /miners (task 13a; design "Traceability table" rows 3.7-3.9).
 *
 * Rows are read from the markup hooks (design TD11): each miner is a tr[data-miner-row] with its
 * data-miner-id, the empty state is [data-empty-state] and the page links are [data-pagination].
 * Other users always own miners too, so a list that leaked them would show it.
 */
final class MinerListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        fake()->seed(20261207);
    }

    #[Group('req-3.7')]
    public function test_3_7_lists_only_own_miners(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $carol = User::factory()->create();

        $aliceFirst = Miner::factory()->for($alice)->create(['name' => 'Alice rig one', 'pool_url' => 'stratum+tcp://pool-101.example.com:3333']);
        $bobs = Miner::factory()->for($bob)->create(['name' => 'Bob rig', 'pool_url' => 'stratum+tcp://pool-202.example.com:3333', 'worker_name' => 'bob-worker']);
        $aliceSecond = Miner::factory()->for($alice)->create(['name' => 'Alice rig two', 'pool_url' => 'stratum+tcp://pool-102.example.com:3333']);
        $carols = Miner::factory()->for($carol)->create(['name' => 'Carol rig']);

        // Alice: her two miners, newest first, and nothing of Bob's or Carol's.
        $response = $this->actingAs($alice)->get(route('miners.index'))->assertOk();
        $this->assertSame([(string) $aliceSecond->id, (string) $aliceFirst->id], $this->rowIds($response));
        $response->assertSeeText('Alice rig one')->assertSeeText('Alice rig two');
        $response->assertDontSeeText('Bob rig')->assertDontSeeText('pool-202.example.com')->assertDontSeeText('bob-worker');
        $response->assertDontSeeText('Carol rig');
        $response->assertDontSee(route('miners.show', $bobs), false);
        $response->assertDontSee(route('miners.show', $carols), false);

        // Bob: only his.
        $response = $this->actingAs($bob)->get(route('miners.index'))->assertOk();
        $this->assertSame([(string) $bobs->id], $this->rowIds($response));
        $response->assertDontSeeText('Alice rig');

        // A page parameter does not widen the list.
        $this->assertSame([], $this->rowIds($this->actingAs($bob)->get(route('miners.index', ['page' => 2]))->assertOk()));
    }

    #[Group('req-3.7')]
    public function test_3_7_the_list_needs_a_signed_in_user(): void
    {
        Miner::factory()->create(['name' => 'Somebody rig']);

        $this->get(route('miners.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[Group('req-3.8')]
    public function test_3_8_empty_state_links_to_add_miner(): void
    {
        $user = User::factory()->create();
        Miner::factory()->count(3)->create();   // other users' miners do not count

        $response = $this->actingAs($user)->get(route('miners.index'))->assertOk();
        $document = $this->document($response);

        $empty = $document->querySelector('[data-empty-state]');
        $this->assertNotNull($empty, 'The empty state is shown.');
        $this->assertStringContainsString('You have not added any miners yet.', (string) $empty->textContent);
        $this->assertCount(0, $document->querySelectorAll('[data-miner-row]'));
        $this->assertNull($document->querySelector('[data-pagination]'));

        // Its link leads to the add-miner form.
        $link = $empty->querySelector('a[href]');
        $this->assertNotNull($link, 'The empty state has a link.');
        $this->assertSame(route('miners.create'), $link->getAttribute('href'));
        $this->assertNotSame('', trim((string) $link->textContent), 'The link has visible text.');
        $form = $this->document($this->get((string) $link->getAttribute('href'))->assertOk());
        $this->assertSame(route('miners.store'), $form->querySelector('form[data-miner-form]')?->getAttribute('action'));

        // Control: once the user owns a miner, the empty state is gone.
        Miner::factory()->for($user)->create();
        $document = $this->document($this->get(route('miners.index'))->assertOk());
        $this->assertNull($document->querySelector('[data-empty-state]'));
        $this->assertCount(1, $document->querySelectorAll('[data-miner-row]'));
    }

    #[Group('req-3.9')]
    public function test_3_9_paginates_in_pages_of_25(): void
    {
        $user = User::factory()->create();
        $ids = $this->createMinersFor($user, 26);
        Miner::factory()->count(30)->create();   // other users' miners never fill a page

        // Page 1: the newest 25.
        $page1 = $this->actingAs($user)->get(route('miners.index'))->assertOk();
        $this->assertSame(array_slice($ids, 0, 25), $this->rowIds($page1));

        $nav = $this->document($page1)->querySelector('[data-pagination]');
        $this->assertNotNull($nav, 'Page links are shown.');
        $this->assertSame('Page 1 of 2', trim((string) $nav->querySelector('[aria-current="page"]')?->textContent));
        $this->assertNull($nav->querySelector('a[rel="prev"]'));
        $next = $nav->querySelector('a[rel="next"]')?->getAttribute('href');
        $this->assertSame(route('miners.index', ['page' => 2]), $next);

        // Page 2: the 26th, the oldest.
        $page2 = $this->get((string) $next)->assertOk();
        $this->assertSame([$ids[25]], $this->rowIds($page2));

        $nav = $this->document($page2)->querySelector('[data-pagination]');
        $this->assertSame('Page 2 of 2', trim((string) $nav?->querySelector('[aria-current="page"]')?->textContent));
        $this->assertNull($nav?->querySelector('a[rel="next"]'));
        $this->assertSame(route('miners.index', ['page' => 1]), $nav?->querySelector('a[rel="prev"]')?->getAttribute('href'));

        // Together the two pages hold every miner exactly once.
        $all = array_merge($this->rowIds($page1), $this->rowIds($page2));
        $this->assertSame($ids, $all);
        $this->assertCount(26, array_unique($all));

        // No third page.
        $this->assertSame([], $this->rowIds($this->get(route('miners.index', ['page' => 3]))->assertOk()));
    }

    #[Group('req-3.9')]
    public function test_3_9_exactly_25_miners_have_no_page_2(): void
    {
        $user = User::factory()->create();
        $ids = $this->createMinersFor($user, 25);
        Miner::factory()->count(5)->create();

        $document = $this->document($this->actingAs($user)->get(route('miners.index'))->assertOk());
        $this->assertSame($ids, $this->idsIn($document));
        $this->assertNull($document->querySelector('[data-pagination]'), 'No page links.');
        $this->assertNull($document->querySelector('a[rel="next"]'));

        $this->assertSame([], $this->rowIds($this->get(route('miners.index', ['page' => 2]))->assertOk()), 'Page 2 is empty.');
    }

    #[Group('req-3.9')]
    public function test_3_9_fifty_one_miners_make_three_pages(): void
    {
        $user = User::factory()->create();
        $ids = $this->createMinersFor($user, 51);

        $this->actingAs($user);
        $pages = [];

        foreach ([1, 2, 3] as $page) {
            $response = $this->get(route('miners.index', ['page' => $page]))->assertOk();
            $pages[$page] = $this->rowIds($response);
            $this->assertSame("Page {$page} of 3", trim((string) $this->document($response)->querySelector('[data-pagination] [aria-current="page"]')?->textContent));
        }

        $this->assertSame([25, 25, 1], array_map('count', array_values($pages)));
        $this->assertSame($ids, array_merge(...array_values($pages)));
    }

    // ---------------------------------------------------------------------------------------------

    /** @return list<string> the new miners' IDs, newest first (the list's order) */
    private function createMinersFor(User $user, int $count): array
    {
        return Miner::factory()->for($user)->count($count)->create()
            ->pluck('id')->sortDesc()->values()
            ->map(fn (int $id): string => (string) $id)->all();
    }

    /** @return list<string> the data-miner-id of each row, in page order */
    private function rowIds(TestResponse $response): array
    {
        return $this->idsIn($this->document($response));
    }

    /** @return list<string> */
    private function idsIn(HTMLDocument $document): array
    {
        $ids = [];

        foreach ($document->querySelectorAll('tr[data-miner-row]') as $row) {
            $ids[] = (string) $row->getAttribute('data-miner-id');
        }

        return $ids;
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
