<?php

namespace Tests\Feature\Miners;

use App\Models\Miner;
use App\Models\User;
use App\Support\PoolUrl;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirements 4.1 and 4.4-4.7, and 5.6 for the change endpoint: the owner changes a miner's pool
 * URL through PATCH /miners/{miner}/pool-url (task 13b; design "Traceability table" rows 4.1,
 * 4.4-4.7, 5.6, sequence "pool change", "API contracts" > miners.pool-url.update).
 *
 * Each outcome is checked in the database (the raw row, the audit table) and in what the user is
 * told. Ownership (4.2, 4.3, 8.1) is in MinerOwnershipTest, the rate limit (4.8) in
 * PoolChangeRateLimitTest. Every pool change request counts against the 5 per minute limit, so no
 * test sends more than 5 as one user.
 */
final class ChangePoolUrlTest extends TestCase
{
    use RefreshDatabase;

    /** RFC 5737. */
    private const CLIENT_IP = '203.0.113.31';

    private const CURRENT = 'stratum+tcp://pool-1.example.com:3333';

    private const CHANGED = 'Pool URL changed.';

    private const UNCHANGED = 'The pool URL is the same as before. Nothing changed.';

    private const POOL_REQUIRED = 'The pool URL field is required.';

    private const POOL_NOT_STRING = 'The pool URL field must be a string.';

    protected function setUp(): void
    {
        parent::setUp();

        fake()->seed(20261207);
        config(['app.debug' => false]);

        $this->freezeTime();
        $this->travelTo('2026-12-07 10:15:30 UTC');
        $this->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP]);
    }

    /**
     * A valid URL that differs from the current one, written in a non-canonical form: its canonical
     * form is saved, the user is told on the miner page, and one audit entry records the change.
     */
    #[Group('req-4.1')]
    public function test_4_1_owner_changes_pool_url_and_is_told(): void
    {
        $owner = User::factory()->create();
        $miner = $this->minerOf($owner);
        $sibling = Miner::factory()->for($owner)->create(['pool_url' => 'stratum+tcp://pool-50.example.com:3333']);
        $siblingBefore = $this->rawMiner($sibling);

        $this->changePoolUrl($owner, $miner, 'STRATUM+SSL://Pool-2.Example.COM:4444/')
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', self::CHANGED);

        $this->assertSame('stratum+ssl://pool-2.example.com:4444', $this->rawMiner($miner)['pool_url'], 'Saved in canonical form.');
        $this->assertSame($siblingBefore, $this->rawMiner($sibling), 'Only this miner changes.');
        $this->assertSame([[
            'miner_id' => $miner->id,
            'user_id' => $owner->id,
            'old_pool_url' => self::CURRENT,
            'new_pool_url' => 'stratum+ssl://pool-2.example.com:4444',
            'ip_address' => self::CLIENT_IP,
            'created_at' => '2026-12-07 10:15:30',
        ]], $this->auditRows());

        // The miner page the user lands on confirms the change and shows the new URL.
        $page = $this->document($this->get(route('miners.show', $miner))->assertOk());
        $this->assertSame(self::CHANGED, trim((string) $page->querySelector('[role="status"]')?->textContent));
        $this->assertSame('stratum+ssl://pool-2.example.com:4444', trim((string) $page->querySelector('[data-miner-pool-url]')?->textContent));
    }

    /** A visitor who is not signed in: sent to sign in (a JSON client gets 401), nothing changes. */
    #[Group('req-4.4')]
    public function test_4_4_guest_redirected_and_miner_unchanged(): void
    {
        $owner = User::factory()->create();
        $miner = $this->minerOf($owner);
        $before = $this->rawMiner($miner);
        $this->travel(1)->minutes();

        $this->from(route('miners.show', $miner))
            ->patch(route('miners.pool-url.update', $miner), ['pool_url' => 'stratum+tcp://pool-2.example.com:3333', 'user_id' => $owner->id])
            ->assertRedirect('/login');
        $this->assertSame(route('login'), url('/login'));
        $this->patchJson(route('miners.pool-url.update', $miner), ['pool_url' => 'stratum+tcp://pool-2.example.com:3333'])
            ->assertUnauthorized();

        $this->assertGuest();
        $this->assertSame($before, $this->rawMiner($miner));
        $this->assertSame(0, $this->auditCount());
    }

    /**
     * Name, IP address, worker name, owner and miner identifiers sent along with a valid pool URL
     * are ignored: only the pool URL (and updated_at) of this miner change, and the audit entry
     * names the signed-in owner and this miner.
     */
    #[Group('req-4.5')]
    public function test_4_5_only_pool_url_changes(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $miner = $this->minerOf($owner);
        $othersMiner = Miner::factory()->for($other)->create(['pool_url' => 'stratum+tcp://pool-70.example.com:3333']);
        $before = $this->rawMiner($miner);
        $othersBefore = $this->rawMiner($othersMiner);
        $extra = [
            'name' => 'Renamed rig',
            'ip_address' => '198.51.100.66',
            'worker_name' => 'stolen.worker',
            'user_id' => $other->id,
            'owner' => $other->id,
            'owner_id' => $other->id,
            'miner_id' => $othersMiner->id,
            'id' => $othersMiner->id + 500,
        ];

        $this->travel(5)->minutes();
        $this->changePoolUrl($owner, $miner, 'stratum+tcp://pool-2.example.com:3333', $extra)
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', self::CHANGED);

        $after = $this->rawMiner($miner);
        $this->assertSame('stratum+tcp://pool-2.example.com:3333', $after['pool_url']);
        $this->assertSame('2026-12-07 10:20:30', $after['updated_at']);
        $this->assertSame(Arr::except($before, ['pool_url', 'updated_at']), Arr::except($after, ['pool_url', 'updated_at']), 'Name, IP address, worker name, owner and ID are as before.');

        // The same through JSON.
        $this->travel(1)->minutes();
        $this->changePoolUrl($owner, $miner, 'stratum+tcp://pool-3.example.com:3333', $extra, json: true)
            ->assertRedirect(route('miners.show', $miner));

        $after = $this->rawMiner($miner);
        $this->assertSame('stratum+tcp://pool-3.example.com:3333', $after['pool_url']);
        $this->assertSame(Arr::except($before, ['pool_url', 'updated_at']), Arr::except($after, ['pool_url', 'updated_at']));

        $this->assertSame($othersBefore, $this->rawMiner($othersMiner), 'The other user\'s miner is untouched.');
        $this->assertSame(0, Miner::query()->whereKey($othersMiner->id + 500)->count());
        $this->assertSame(
            [[$miner->id, $owner->id], [$miner->id, $owner->id]],
            array_map(static fn (array $row): array => [$row['miner_id'], $row['user_id']], $this->auditRows()),
        );
    }

    /**
     * Values the pool URL rules refuse (Requirement 5), plus a missing value and one that is not a
     * string. The expected message is given for the first three; for the others it is the pool URL
     * rule's own message for that value.
     *
     * @return array<string, array{mixed, ?string}>
     */
    public static function invalidPoolUrls(): array
    {
        return [
            'empty' => ['', self::POOL_REQUIRED],
            'missing (null)' => [null, self::POOL_REQUIRED],
            'not a string' => [['stratum+tcp://pool-2.example.com:3333'], self::POOL_NOT_STRING],
            'http scheme' => ['http://pool-2.example.com:3333', null],
            'user name and password' => ['stratum+tcp://worker:hunter2secret@pool-2.example.com:3333', null],
            'no port' => ['stratum+tcp://pool-2.example.com', null],
            'port out of range' => ['stratum+tcp://pool-2.example.com:65536', null],
            'single-label host' => ['stratum+tcp://localhost:3333', null],
            'a path' => ['stratum+tcp://pool-2.example.com:3333/extra', null],
            'leading space (not trimmed)' => [' stratum+tcp://pool-2.example.com:3333', null],
            'trailing line break' => ["stratum+tcp://pool-2.example.com:3333\n", null],
            'longer than 255 characters' => ['stratum+tcp://'.str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 50).'.example.com:3333', null],
        ];
    }

    /**
     * The owner's request with an invalid URL: a field error on pool_url and no other field, no
     * success message, the stored URL kept and no audit entry. A JSON client gets 422.
     */
    #[DataProvider('invalidPoolUrls')]
    #[Group('req-4.6')]
    public function test_4_6_invalid_pool_url_rejected_and_current_kept(mixed $poolUrl, ?string $message): void
    {
        if ($message === null) {
            $this->assertIsString($poolUrl);
            $failure = PoolUrl::failure($poolUrl);
            $this->assertNotNull($failure, 'The dataset holds only refused values.');
            $message = str_replace(':attribute', 'pool URL', PoolUrl::MESSAGES[$failure]);
        }

        $owner = User::factory()->create();
        $miner = $this->minerOf($owner);
        $before = $this->rawMiner($miner);
        $this->travel(1)->minutes();

        $json = $this->changePoolUrl($owner, $miner, $poolUrl, json: true)->assertStatus(422);
        $this->assertSame(['pool_url'], array_keys((array) $json->json('errors')), 'Only pool_url is in error.');
        $this->assertContains($message, (array) $json->json('errors.pool_url'));

        $this->changePoolUrl($owner, $miner, $poolUrl)
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionMissing('status');

        $errors = $this->flashedErrors();
        $this->assertSame(['pool_url'], array_keys($errors), 'Only pool_url is in error.');
        $this->assertSame($message, $errors['pool_url'][0]);

        foreach ($errors['pool_url'] as $error) {
            $this->assertStringNotContainsString('hunter2secret', $error, 'The refused value is never repeated.');
        }

        $this->assertSame($before, $this->rawMiner($miner), 'The current pool URL is kept.');
        $this->assertSame(self::CURRENT, $this->rawMiner($miner)['pool_url']);
        $this->assertSame(0, $this->auditCount());
    }

    /**
     * The current URL is stratum+tcp://pool-1.example.com:3333; each of these is the same pool URL
     * once in canonical form (case of scheme and host, a lone trailing slash).
     *
     * @return array<string, array{string}>
     */
    public static function sameUrls(): array
    {
        return [
            'identical' => [self::CURRENT],
            'upper case' => ['STRATUM+TCP://POOL-1.EXAMPLE.COM:3333'],
            'trailing slash' => [self::CURRENT.'/'],
            'mixed case and trailing slash' => ['Stratum+Tcp://Pool-1.Example.com:3333/'],
        ];
    }

    /** No write statement at all, no audit entry, and the user is told that nothing changed. */
    #[DataProvider('sameUrls')]
    #[Group('req-4.7')]
    public function test_4_7_same_pool_url_reports_no_change(string $poolUrl): void
    {
        $owner = User::factory()->create();
        $miner = $this->minerOf($owner);
        $before = $this->rawMiner($miner);

        // A minute later, so any write to the miner would also move updated_at.
        $this->travel(1)->minutes();

        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/\A\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $this->changePoolUrl($owner, $miner, $poolUrl)
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', self::UNCHANGED);

        $this->assertSame([], $writes, 'No write statement.');
        $this->assertSame($before, $this->rawMiner($miner));
        $this->assertSame(0, $this->auditCount());

        $page = $this->document($this->get(route('miners.show', $miner))->assertOk());
        $this->assertSame(self::UNCHANGED, trim((string) $page->querySelector('[role="status"]')?->textContent));
        $this->assertSame(self::CURRENT, trim((string) $page->querySelector('[data-miner-pool-url]')?->textContent));
    }

    /**
     * Every shared pool URL case gets the same verdict through the change endpoint as through
     * adding a miner (CreateMinerTest::test_5_6_create_applies_every_pool_url_case): the canonical
     * form is saved, or the rule's own message is on pool_url and nothing is written.
     */
    #[DataProviderExternal(CreateMinerTest::class, 'everyPoolUrlCase')]
    #[Group('req-5.6')]
    public function test_5_6_change_applies_every_pool_url_case(string $input, ?string $canonical): void
    {
        $rule = PoolUrl::failure($input);
        $this->assertSame($canonical === null, $rule !== null, 'The dataset and the rule agree.');

        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => 'stratum+tcp://current-pool.example.com:3333']);
        $this->assertNotSame('stratum+tcp://current-pool.example.com:3333', $canonical, 'Each valid case is a change.');
        $before = $this->rawMiner($miner);

        $response = $this->changePoolUrl($owner, $miner, $input);

        if ($rule === null) {
            $response->assertRedirect(route('miners.show', $miner))->assertSessionHasNoErrors()->assertSessionHas('status', self::CHANGED);
            $this->assertSame($canonical, $this->rawMiner($miner)['pool_url']);
            $this->assertSame([$canonical], array_column($this->auditRows(), 'new_pool_url'));

            return;
        }

        // An empty value is refused by "required" before the pool URL rule runs.
        $expected = $input === '' ? self::POOL_REQUIRED : str_replace(':attribute', 'pool URL', PoolUrl::MESSAGES[$rule]);

        $response->assertRedirect(route('miners.show', $miner));
        $this->assertSame(['pool_url' => [$expected]], $this->flashedErrors());
        $this->assertSame($before, $this->rawMiner($miner));
        $this->assertSame(0, $this->auditCount());
    }

    private function minerOf(User $owner): Miner
    {
        return Miner::factory()->for($owner)->create([
            'name' => 'Rack A, rig 1',
            'ip_address' => '192.0.2.10',
            'pool_url' => self::CURRENT,
            'worker_name' => 'rack-a.rig1',
        ]);
    }

    /**
     * PATCH miners.pool-url.update as $user, from the miner page, as its form does.
     *
     * @param  array<string, mixed>  $extra  other fields sent along
     */
    private function changePoolUrl(User $user, Miner $miner, mixed $poolUrl, array $extra = [], bool $json = false): TestResponse
    {
        $this->actingAs($user)->from(route('miners.show', $miner));
        $data = ['pool_url' => $poolUrl] + $extra;

        return $json
            ? $this->patchJson(route('miners.pool-url.update', $miner), $data)
            : $this->patch(route('miners.pool-url.update', $miner), $data);
    }

    /** @return array<string, mixed> the miner's row as stored */
    private function rawMiner(Miner $miner): array
    {
        return (array) DB::table('miners')->where('id', $miner->id)->first();
    }

    /** @return list<array<string, mixed>> the audit rows without their IDs, oldest first */
    private function auditRows(): array
    {
        return DB::table('pool_change_logs')->orderBy('id')->get()
            ->map(static fn (object $row): array => Arr::except((array) $row, ['id']))
            ->all();
    }

    private function auditCount(): int
    {
        return DB::table('pool_change_logs')->count();
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
