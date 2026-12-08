<?php

namespace Tests\Feature\MinersSmoke;

use App\Models\Miner;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 8: the miner list (3.7-3.9) through MinerController@index. The traceability tests for
 * Requirement 3 come in task 13.
 */
final class MinerListTest extends TestCase
{
    use RefreshDatabase;

    #[Group('req-3.7')]
    public function test_3_7_the_list_shows_only_the_users_own_miners_newest_first(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $first = Miner::factory()->for($alice)->create(['name' => 'Alice first']);
        $bobs = Miner::factory()->for($bob)->create(['name' => 'Bob only']);
        $second = Miner::factory()->for($alice)->create(['name' => 'Alice second']);

        $response = $this->actingAs($alice)->get(route('miners.index'))->assertOk();

        $this->assertSame([(string) $second->id, (string) $first->id], $this->rowIds($response), 'Own miners only, newest first.');
        $response->assertDontSeeText('Bob only');
        $response->assertDontSee(route('miners.show', $bobs), false);

        // And the other way round.
        $response = $this->actingAs($bob)->get(route('miners.index'))->assertOk();
        $this->assertSame([(string) $bobs->id], $this->rowIds($response));
        $response->assertDontSeeText('Alice first');
    }

    #[Group('req-3.8')]
    public function test_3_8_a_user_without_miners_sees_the_empty_state_with_a_link_to_add_one(): void
    {
        $user = User::factory()->create();
        Miner::factory()->create(['name' => 'Someone else']);   // another user's miner does not count

        $response = $this->actingAs($user)->get(route('miners.index'))->assertOk()->assertSeeText('Your miners');
        $document = $this->document($response);

        $empty = $document->querySelector('[data-empty-state]');
        $this->assertNotNull($empty);
        $this->assertStringContainsString('You have not added any miners yet.', (string) $empty->textContent);
        $this->assertNotNull($empty->querySelector('a[href="'.route('miners.create').'"]'), 'A link to add a miner.');
        $this->assertCount(0, $document->querySelectorAll('[data-miner-row]'));
        $response->assertDontSeeText('Someone else');

        // Control: with a miner, there is no empty state.
        Miner::factory()->for($user)->create();
        $document = $this->document($this->get(route('miners.index'))->assertOk());
        $this->assertNull($document->querySelector('[data-empty-state]'));
        $this->assertCount(1, $document->querySelectorAll('[data-miner-row]'));
    }

    #[Group('req-3.9')]
    public function test_3_9_more_than_25_miners_are_split_into_pages_of_25(): void
    {
        $user = User::factory()->create();
        $ids = Miner::factory()->for($user)->count(26)->create()->pluck('id')->sortDesc()->values()
            ->map(fn (int $id): string => (string) $id)->all();
        Miner::factory()->count(30)->create();   // other users' miners never fill a page

        $page1 = $this->actingAs($user)->get(route('miners.index'))->assertOk();
        $this->assertSame(array_slice($ids, 0, 25), $this->rowIds($page1));
        $this->assertSame('Page 1 of 2', trim((string) $this->document($page1)->querySelector('[data-pagination] [aria-current="page"]')?->textContent));

        $next = $this->document($page1)->querySelector('[data-pagination] a[rel="next"]')?->getAttribute('href');
        $this->assertSame(route('miners.index', ['page' => 2]), $next);

        $page2 = $this->get((string) $next)->assertOk();
        $this->assertSame([$ids[25]], $this->rowIds($page2));
        $this->assertNotNull($this->document($page2)->querySelector('[data-pagination] a[rel="prev"]'));

        // Past the last page: no rows, and not the empty state (the user does own miners).
        $page3 = $this->document($this->get(route('miners.index', ['page' => 3]))->assertOk());
        $this->assertCount(0, $page3->querySelectorAll('[data-miner-row]'));
        $this->assertNull($page3->querySelector('[data-empty-state]'));
    }

    #[Group('req-3.9')]
    public function test_3_9_exactly_25_miners_fit_on_one_page_without_page_links(): void
    {
        $user = User::factory()->create();
        Miner::factory()->for($user)->count(25)->create();

        $document = $this->document($this->actingAs($user)->get(route('miners.index'))->assertOk());

        $this->assertCount(25, $document->querySelectorAll('[data-miner-row]'));
        $this->assertNull($document->querySelector('[data-pagination]'));
    }

    #[Group('req-3.7')]
    public function test_3_7_the_list_needs_sign_in(): void
    {
        $this->get(route('miners.index'))->assertRedirect(route('login'));
        $this->get(route('miners.create'))->assertRedirect(route('login'));
        $this->post(route('miners.store'), [])->assertRedirect(route('login'));
    }

    /** NFR-1 (escaping, design TS6 NFR-1d): a miner name is shown as text on both pages. */
    #[Group('req-nfr1')]
    public function test_nfr1_a_miner_name_with_markup_is_shown_escaped_on_the_list_and_the_miner_page(): void
    {
        $raw = '<script>alert("x")</script>"\'&';
        $user = User::factory()->create();
        $miner = Miner::factory()->for($user)->create(['name' => $raw]);

        $this->actingAs($user);

        foreach ([route('miners.index'), route('miners.show', $miner)] as $uri) {
            $response = $this->get($uri)->assertOk();

            $response->assertDontSee($raw, false);
            $response->assertSee(e($raw), false);
            $this->assertCount(0, $this->document($response)->querySelectorAll('script'), $uri);
        }
    }

    /** @return list<string> the data-miner-id of each row, in page order */
    private function rowIds(TestResponse $response): array
    {
        $ids = [];

        foreach ($this->document($response)->querySelectorAll('[data-miner-row]') as $row) {
            $ids[] = (string) $row->getAttribute('data-miner-id');
        }

        return $ids;
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
