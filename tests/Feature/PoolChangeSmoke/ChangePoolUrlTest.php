<?php

namespace Tests\Feature\PoolChangeSmoke;

use App\Actions\ChangeMinerPoolUrl;
use App\Actions\PoolUrlChangeResult;
use App\Http\Middleware\RequireCsrfToken;
use App\Models\Miner;
use App\Models\User;
use App\Support\PoolUrl;
use App\Support\SecurityLog;
use Database\Factories\MinerFactory;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Task 9: the owner changes a miner's pool URL (4.1, 4.3-4.7, 6.1, 6.3, 6.5; design "API contracts"
 * > miners.pool-url.update). The rate limit is in PoolChangeRateLimitTest, atomicity and the
 * concurrent change in PoolChangeAtomicityTest. The traceability tests come in task 13.
 */
final class ChangePoolUrlTest extends TestCase
{
    use InteractsWithPoolChanges;
    use RefreshDatabase;

    private const CHANGED = 'Pool URL changed.';

    private const UNCHANGED = 'The pool URL is the same as before. Nothing changed.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->travelTo(Carbon::parse('2026-12-07 10:15:30', 'UTC'));
    }

    /** @return array<string, array{bool}> */
    public static function formats(): array
    {
        return ['HTML' => [false], 'JSON' => [true]];
    }

    #[Group('req-4.1')]
    #[Group('req-6.1')]
    #[Group('req-nfr5')]
    public function test_4_1_6_1_the_owners_change_stores_the_canonical_url_and_writes_exactly_one_audit_entry(): void
    {
        $this->assertSame('UTC', config('app.timezone'));

        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);
        $sibling = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(50)]);
        $siblingBefore = $this->rawMiner($sibling);
        $logs = LogCapture::start();

        $this->changePoolUrl($owner, $miner, 'STRATUM+SSL://Pool-2.Example.COM:4444/')
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', self::CHANGED);

        $this->assertSame('stratum+ssl://pool-2.example.com:4444', $this->rawPoolUrl($miner));
        $this->assertSame($siblingBefore, $this->rawMiner($sibling), 'Only this miner changes.');

        $entries = DB::table('pool_change_logs')->get()->map(fn (object $row): array => (array) $row)->all();
        $this->assertCount(1, $entries);
        $this->assertSame([
            'miner_id' => $miner->id,
            'user_id' => $owner->id,
            'old_pool_url' => MinerFactory::poolUrl(1),
            'new_pool_url' => 'stratum+ssl://pool-2.example.com:4444',
            'ip_address' => self::CLIENT_IP,
            'created_at' => '2026-12-07 10:15:30',
        ], Arr::except($entries[0], ['id']));

        // NFR-5 control: a successful change writes no security record.
        $this->assertSame([], $logs->records('security'));
    }

    #[Group('req-4.1')]
    #[Group('req-6.6')]
    public function test_4_1_the_miner_page_confirms_the_change_and_lists_it_in_the_history(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);

        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(2))->assertRedirect(route('miners.show', $miner));

        $document = $this->document($this->get(route('miners.show', $miner))->assertOk());

        $this->assertSame(self::CHANGED, trim((string) $document->querySelector('[role="status"]')?->textContent));
        $this->assertSame(MinerFactory::poolUrl(2), trim((string) $document->querySelector('[data-miner-pool-url]')?->textContent));
        $this->assertSame(MinerFactory::poolUrl(2), $document->querySelector('form[data-pool-change-form] input#pool_url')?->getAttribute('value'));

        $rows = $document->querySelectorAll('[data-pool-history] [data-history-row]');
        $this->assertCount(1, $rows);
        $this->assertSame(
            ['2026-12-07 10:15:30', MinerFactory::poolUrl(1), MinerFactory::poolUrl(2), self::CLIENT_IP],
            array_map(static fn ($cell): string => trim((string) $cell->textContent), iterator_to_array($rows->item(0)->querySelectorAll('td'))),
        );
    }

    /** The form: PATCH with pool_url only, prefilled, labelled with an example, above the history. */
    #[Group('req-4.1')]
    #[Group('req-6.4')]
    #[Group('req-nfr6')]
    public function test_4_1_the_miner_page_has_a_pool_change_form_above_the_read_only_history(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);

        $response = $this->actingAs($owner)->get(route('miners.show', $miner))->assertOk();
        $html = (string) $response->getContent();
        $document = $this->document($response);

        $form = $document->querySelector('form[data-pool-change-form]');
        $this->assertNotNull($form);
        $this->assertSame('POST', strtoupper((string) $form->getAttribute('method')));
        $this->assertSame(route('miners.pool-url.update', $miner), $form->getAttribute('action'));
        $this->assertSame('PATCH', $form->querySelector('input[type="hidden"][name="_method"]')?->getAttribute('value'));
        $this->assertNotNull($form->querySelector('input[type="hidden"][name="_token"]'));

        $fields = array_map(static fn ($field): string => (string) $field->getAttribute('name'), iterator_to_array($form->querySelectorAll('input, select, textarea')));
        sort($fields);
        $this->assertSame(['_method', '_token', 'pool_url'], $fields, 'The form sends the pool URL only (4.5).');

        // Design TD11: id, visible label with an example, prefilled with the current value.
        $input = $form->querySelector('input#pool_url');
        $this->assertSame('pool_url', $input?->getAttribute('name'));
        $this->assertSame(MinerFactory::poolUrl(1), $input?->getAttribute('value'));
        $this->assertFalse($input->hasAttribute('aria-invalid'));
        $this->assertStringContainsString('stratum+tcp://pool.example.com:3333', (string) $document->querySelector('label[for="pool_url"]')?->textContent);

        // Outside the history block and before it; the history stays read-only (6.4).
        $this->assertNotNull($document->querySelector('[data-pool-history]'));
        $this->assertCount(0, $document->querySelectorAll('[data-pool-history] form, [data-pool-history] input, [data-pool-history] button'));
        $this->assertLessThan(strpos($html, 'data-pool-history'), strpos($html, 'data-pool-change-form'));

        // NFR-10: no inline script or style.
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringNotContainsString('style=', $html);
    }

    #[DataProvider('formats')]
    #[Group('req-4.3')]
    #[Group('req-6.3')]
    #[Group('req-nfr5')]
    public function test_4_3_another_users_miner_gets_the_same_404_as_a_missing_miner_and_is_left_unchanged(bool $json): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['name' => 'Owner rig', 'pool_url' => MinerFactory::poolUrl(1)]);
        $own = Miner::factory()->for($intruder)->create(['pool_url' => MinerFactory::poolUrl(10)]);
        $before = $this->rawMiner($miner);
        $ownBefore = $this->rawMiner($own);
        $logs = LogCapture::start(['security']);

        $missing = $this->changePoolUrl($intruder, $miner->id + 1000, MinerFactory::poolUrl(2), json: $json)->assertNotFound();
        $notOwned = $this->changePoolUrl($intruder, $miner, MinerFactory::poolUrl(2), ['user_id' => $intruder->id], json: $json)->assertNotFound();

        $this->assertSame((string) $missing->getContent(), (string) $notOwned->getContent());
        $this->assertSame($missing->headers->get('Content-Type'), $notOwned->headers->get('Content-Type'));
        $this->assertStringNotContainsString('Owner rig', (string) $notOwned->getContent());

        if ($json) {
            $notOwned->assertExactJson(['message' => 'Not found.']);
        } else {
            $notOwned->assertSeeText('Page not found.');
        }

        $this->assertSame($before, $this->rawMiner($miner), 'The owner\'s miner is unchanged (4.3).');
        $this->assertSame($ownBefore, $this->rawMiner($own));
        $this->assertSame(0, $this->auditCount(), 'No audit entry (6.3).');

        // NFR-5: the denial for another user's miner is logged; the missing miner is not.
        $records = $logs->recordsWithMessage('security', SecurityLog::MINER_ACCESS_DENIED);
        $this->assertCount(1, $records);
        $this->assertSame([
            'event' => 'miner.access_denied',
            'user_id' => $intruder->id,
            'ip' => self::CLIENT_IP,
            'route' => 'miners.pool-url.update',
            'method' => 'PATCH',
            'reason' => 'not_owner',
            'miner_id' => $miner->id,
        ], $records[0]->context);
        $this->assertCount(1, $logs->records('security'));
    }

    #[Group('req-4.4')]
    #[Group('req-6.3')]
    public function test_4_4_a_guest_is_sent_to_sign_in_and_the_miner_is_left_unchanged(): void
    {
        $miner = Miner::factory()->create(['pool_url' => MinerFactory::poolUrl(1)]);
        $before = $this->rawMiner($miner);

        $this->patch(route('miners.pool-url.update', $miner), ['pool_url' => MinerFactory::poolUrl(2)])
            ->assertRedirect(route('login'));
        $this->patchJson(route('miners.pool-url.update', $miner), ['pool_url' => MinerFactory::poolUrl(2)])
            ->assertUnauthorized();

        $this->assertGuest();
        $this->assertSame($before, $this->rawMiner($miner));
        $this->assertSame(0, $this->auditCount());
    }

    #[Group('req-4.5')]
    #[Group('req-6.1')]
    public function test_4_5_other_fields_in_the_request_are_ignored(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create([
            'name' => 'Rack A, rig 1',
            'ip_address' => '192.0.2.10',
            'pool_url' => MinerFactory::poolUrl(1),
            'worker_name' => 'rack-a.rig1',
        ]);
        $othersMiner = Miner::factory()->for($other)->create(['pool_url' => MinerFactory::poolUrl(70)]);
        $before = $this->rawMiner($miner);
        $othersBefore = $this->rawMiner($othersMiner);

        $this->travel(5)->minutes();

        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(2), [
            'name' => 'Renamed rig',
            'ip_address' => '198.51.100.66',
            'worker_name' => 'stolen.worker',
            'user_id' => $other->id,
            'miner_id' => $othersMiner->id,
            'id' => $othersMiner->id,
            'old_pool_url' => MinerFactory::poolUrl(98),
            'new_pool_url' => MinerFactory::poolUrl(99),
            'ip' => '198.51.100.66',
            'created_at' => '2000-01-01 00:00:00',
            'updated_at' => '2000-01-01 00:00:00',
        ])->assertRedirect(route('miners.show', $miner))->assertSessionHas('status', self::CHANGED);

        $after = $this->rawMiner($miner);
        $this->assertSame(MinerFactory::poolUrl(2), $after['pool_url']);
        $this->assertSame('2026-12-07 10:20:30', $after['updated_at']);
        $this->assertSame(Arr::except($before, ['pool_url', 'updated_at']), Arr::except($after, ['pool_url', 'updated_at']));
        $this->assertSame($othersBefore, $this->rawMiner($othersMiner));

        $this->assertSame([
            'miner_id' => $miner->id,
            'user_id' => $owner->id,
            'old_pool_url' => MinerFactory::poolUrl(1),
            'new_pool_url' => MinerFactory::poolUrl(2),
            'ip_address' => self::CLIENT_IP,
            'created_at' => '2026-12-07 10:20:30',
        ], Arr::except((array) DB::table('pool_change_logs')->sole(), ['id']));
    }

    /**
     * Values the pool URL rules refuse (Requirement 5), plus a value that is not a string.
     *
     * @return array<string, array{mixed}>
     */
    public static function invalidPoolUrls(): array
    {
        return [
            'empty' => [''],
            'spaces only' => ['   '],
            'missing (null)' => [null],
            'not a string' => [['stratum+tcp://pool.example.com:3333']],
            'another scheme' => ['http://pool.example.com:3333'],
            'user name and password' => ['stratum+tcp://worker:hunter2secret@pool.example.com:3333'],
            'no port' => ['stratum+tcp://pool.example.com'],
            'a path' => ['stratum+tcp://pool.example.com:3333/extra'],
            'leading space (not trimmed)' => [' stratum+tcp://pool.example.com:3333'],
            'trailing line break' => ["stratum+tcp://pool.example.com:3333\n"],
            'port out of range' => ['stratum+tcp://pool.example.com:65536'],
            'longer than 255 bytes' => ['stratum+tcp://'.str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 50).'.example.com:3333'],
        ];
    }

    #[DataProvider('invalidPoolUrls')]
    #[Group('req-4.6')]
    #[Group('req-6.3')]
    public function test_4_6_6_3_an_invalid_pool_url_is_refused_with_a_field_error_and_nothing_is_written(mixed $poolUrl): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);
        $before = $this->rawMiner($miner);

        $this->changePoolUrl($owner, $miner, $poolUrl)
            ->assertRedirect(route('miners.show', $miner))
            ->assertSessionHasErrors('pool_url')
            ->assertSessionMissing('status');

        $this->assertSame($before, $this->rawMiner($miner));
        $this->assertSame(0, $this->auditCount());

        // The message never repeats the refused value, which may hold a password.
        foreach (session('errors')->get('pool_url') as $message) {
            $this->assertStringNotContainsString('hunter2secret', $message);
        }

        // The page the user is sent back to works, whatever was sent.
        $this->get(route('miners.show', $miner))->assertOk();
    }

    #[Group('req-4.6')]
    #[Group('req-nfr6')]
    public function test_4_6_the_refused_value_is_marked_on_the_form_and_json_gets_422(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);
        $refused = 'stratum+tcp://pool.example.com';

        $this->changePoolUrl($owner, $miner, $refused)->assertRedirect(route('miners.show', $miner));
        $document = $this->document($this->get(route('miners.show', $miner))->assertOk());

        $this->assertStringStartsWith('Error: ', $document->title);
        $input = $document->querySelector('form[data-pool-change-form] input#pool_url');
        $this->assertSame($refused, $input?->getAttribute('value'), 'The refused value is shown for correction.');
        $this->assertSame('true', $input?->getAttribute('aria-invalid'));
        $this->assertSame('pool_url-error', $input?->getAttribute('aria-describedby'));
        $this->assertStringContainsString(
            'must have the form stratum+tcp://host:port',
            (string) $document->querySelector('#pool_url-error')?->textContent,
        );
        $this->assertNotNull($document->querySelector('#error-summary a[href="#pool_url"]'));
        $this->assertSame(MinerFactory::poolUrl(1), trim((string) $document->querySelector('[data-miner-pool-url]')?->textContent), 'The current value is still shown.');

        $response = $this->changePoolUrl($owner, $miner, $refused, ['name' => ''], json: true)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pool_url']);
        $this->assertSame(['pool_url'], array_keys((array) $response->json('errors')), 'Only pool_url is validated.');

        // A value that is not a string: the form falls back to the current value.
        $this->changePoolUrl($owner, $miner, ['x'])->assertRedirect(route('miners.show', $miner));
        $document = $this->document($this->get(route('miners.show', $miner))->assertOk());
        $this->assertSame(MinerFactory::poolUrl(1), $document->querySelector('input#pool_url')?->getAttribute('value'));

        $this->assertSame(MinerFactory::poolUrl(1), $this->rawPoolUrl($miner));
        $this->assertSame(0, $this->auditCount());
    }

    /**
     * The current URL is stratum+tcp://pool-1.example.com:3333; each of these is the same pool URL
     * (design TS9 6: compare the canonical forms).
     *
     * @return array<string, array{string}>
     */
    public static function sameUrls(): array
    {
        return [
            'identical' => ['stratum+tcp://pool-1.example.com:3333'],
            'upper case' => ['STRATUM+TCP://POOL-1.EXAMPLE.COM:3333'],
            'trailing slash' => ['stratum+tcp://pool-1.example.com:3333/'],
            'mixed case and trailing slash' => ['Stratum+Tcp://Pool-1.Example.com:3333/'],
        ];
    }

    #[DataProvider('sameUrls')]
    #[Group('req-4.7')]
    #[Group('req-6.3')]
    public function test_4_7_6_3_the_same_url_changes_nothing_and_says_so(string $poolUrl): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);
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

        $this->assertSame([], $writes, 'No write statement at all.');
        $this->assertSame($before, $this->rawMiner($miner));
        $this->assertSame(0, $this->auditCount());

        $document = $this->document($this->get(route('miners.show', $miner))->assertOk());
        $this->assertSame(self::UNCHANGED, trim((string) $document->querySelector('[role="status"]')?->textContent));
        $this->assertNotNull($document->querySelector('[data-history-empty]'));
    }

    /**
     * Client-address headers that must be ignored: no proxy is trusted (6.5, ADR-11).
     *
     * @return array<string, array{array<string, string>}>
     */
    public static function forwardingHeaders(): array
    {
        return [
            'X-Forwarded-For' => [['X-Forwarded-For' => '198.51.100.99']],
            'X-Forwarded-For list' => [['X-Forwarded-For' => '198.51.100.99, 10.0.0.1']],
            'X-Real-IP' => [['X-Real-IP' => '198.51.100.99']],
            'Forwarded' => [['Forwarded' => 'for=198.51.100.99;proto=https']],
            'all of them' => [[
                'X-Forwarded-For' => '198.51.100.99',
                'X-Forwarded-Host' => 'evil.example.com',
                'X-Real-IP' => '198.51.100.98',
                'Forwarded' => 'for=198.51.100.97',
                'Client-IP' => '198.51.100.96',
            ]],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('forwardingHeaders')]
    #[Group('req-6.5')]
    #[Group('req-6.1')]
    public function test_6_5_the_audit_entry_records_the_connecting_client_not_a_forwarded_address(array $headers): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);

        $this->withHeaders($headers);
        $this->changePoolUrl($owner, $miner, MinerFactory::poolUrl(2))->assertRedirect(route('miners.show', $miner));

        $this->assertSame([self::CLIENT_IP], DB::table('pool_change_logs')->pluck('ip_address')->all());
    }

    /** TS8 7: whatever the declaration order, the router runs CSRF, auth, throttle, bindings, can. */
    #[Group('req-4.8')]
    #[Group('req-4.3')]
    public function test_4_8_the_route_runs_csrf_then_auth_then_throttle_then_bindings_then_the_policy(): void
    {
        $route = RouteInventory::routes()->first(fn (RoutingRoute $route) => $route->getName() === 'miners.pool-url.update');
        $this->assertInstanceOf(RoutingRoute::class, $route);

        $this->assertSame('PATCH miners/{miner}/pool-url (miners.pool-url.update)', RouteInventory::describe($route));
        $this->assertSame(['web', 'auth', 'throttle:pool-change', 'can:update,miner'], RouteInventory::declaredMiddleware($route));

        $resolved = array_map(static fn (string $m): string => explode(':', $m, 2)[0], RouteInventory::resolvedMiddleware($route));
        $positions = array_map(
            static fn (string $class): int|false => array_search($class, $resolved, true),
            [RequireCsrfToken::class, Authenticate::class, ThrottleRequests::class, SubstituteBindings::class, Authorize::class],
        );

        foreach ($positions as $position) {
            $this->assertIsInt($position, implode(', ', $resolved));
        }

        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, implode(', ', $resolved));
    }

    /**
     * The Action compares canonical forms even if a stored value is not canonical (rows written
     * outside the Miner model), and records the old value exactly as it was stored.
     */
    #[Group('req-4.7')]
    #[Group('req-6.1')]
    public function test_4_7_the_action_compares_canonical_forms_and_records_the_stored_old_value(): void
    {
        $owner = User::factory()->create();
        $miner = Miner::factory()->for($owner)->create(['pool_url' => MinerFactory::poolUrl(1)]);
        DB::table('miners')->where('id', $miner->id)->update(['pool_url' => 'STRATUM+TCP://POOL-1.EXAMPLE.COM:3333/']);
        $action = $this->app->make(ChangeMinerPoolUrl::class);

        $this->assertSame(PoolUrlChangeResult::Unchanged, $action->handle($owner, $miner, PoolUrl::parse(MinerFactory::poolUrl(1)), self::CLIENT_IP));
        $this->assertSame('STRATUM+TCP://POOL-1.EXAMPLE.COM:3333/', $this->rawPoolUrl($miner));
        $this->assertSame(0, $this->auditCount());

        $this->assertSame(PoolUrlChangeResult::Changed, $action->handle($owner, $miner, PoolUrl::parse(MinerFactory::poolUrl(2)), self::CLIENT_IP));
        $this->assertSame(MinerFactory::poolUrl(2), $this->rawPoolUrl($miner));
        $this->assertSame(
            ['STRATUM+TCP://POOL-1.EXAMPLE.COM:3333/', MinerFactory::poolUrl(2)],
            array_values((array) DB::table('pool_change_logs')->select('old_pool_url', 'new_pool_url')->sole()),
        );
    }
}
