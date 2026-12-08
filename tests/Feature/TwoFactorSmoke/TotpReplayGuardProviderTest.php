<?php

namespace Tests\Feature\TwoFactorSmoke;

use App\Support\TotpReplayGuardProvider;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Mockery;
use ParagonIE\ConstantTime\Base32;
use PHPUnit\Framework\Attributes\Group;
use PragmaRX\Google2FA\Google2FA;
use ReflectionProperty;
use RuntimeException;
use Tests\Support\FixedClockGoogle2FA;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * Task 6: the TOTP replay guard itself (ADR-30; 2.8, 10.3; TH15), through the container binding
 * that both Fortify's sign-in challenge and its setup confirmation resolve.
 */
final class TotpReplayGuardProviderTest extends TestCase
{
    use RefreshDatabase;

    private FixedClockGoogle2FA $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        $this->travelTo('2026-12-07 10:00:00 UTC');
    }

    #[Group('req-10.3')]
    public function test_10_3_the_app_binds_the_replay_guard_as_a_rebuildable_singleton(): void
    {
        $before = $this->app->make(TwoFactorAuthenticationProvider::class);
        $this->assertInstanceOf(TotpReplayGuardProvider::class, $before, 'It replaces Fortify\'s provider.');
        $this->assertSame($before, $this->app->make(TwoFactorAuthenticationProvider::class), 'A singleton.');

        $this->engine = (new FixedClockGoogle2FA)->bindInto($this->app);
        $after = $this->app->make(TwoFactorAuthenticationProvider::class);

        $this->assertInstanceOf(TotpReplayGuardProvider::class, $after);
        $this->assertNotSame($before, $after, 'Rebuilt with the fixed-clock engine.');
        $this->assertSame($this->engine, (new ReflectionProperty($after, 'engine'))->getValue($after));

        // What Fortify's sign-in challenge and setup confirmation use.
        $confirm = $this->app->make(ConfirmTwoFactorAuthentication::class);
        $this->assertSame($after, (new ReflectionProperty($confirm, 'provider'))->getValue($confirm));
        $this->assertStringContainsString(
            'app(TwoFactorAuthenticationProvider::class)->verify(',
            (string) file_get_contents((new \ReflectionClass(TwoFactorLoginRequest::class))->getFileName()),
            'The challenge resolves the provider from the container.',
        );
    }

    #[Group('req-10.3')]
    #[Group('req-2.8')]
    public function test_10_3_only_a_code_for_a_later_step_than_the_last_accepted_one_is_accepted(): void
    {
        $provider = $this->provider();
        $secret = self::secret(1);
        $step = $this->engine->step();

        $this->assertTrue($provider->verify($secret, Totp::codeForSecret($secret)), 'Current step accepted.');
        $this->assertFalse($provider->verify($secret, Totp::codeForSecret($secret)), 'Same code refused.');
        $this->assertFalse($provider->verify($secret, Totp::codeAtStep($secret, $step - 1)), 'Earlier step refused.');

        $this->assertTrue($provider->verify($secret, Totp::codeAtStep($secret, $step + 1)), 'Next step accepted.');
        $this->engine->advance();
        $this->assertFalse($provider->verify($secret, Totp::codeForSecret($secret)), 'Next step refused again once current.');

        $this->engine->advance();
        $this->assertTrue($provider->verify($secret, Totp::codeForSecret($secret)), 'A later step is accepted.');

        // Outside the window: refused, and nothing recorded.
        $this->assertFalse($provider->verify($secret, Totp::codeAtStep($secret, $this->engine->step() + 2)));
        $this->assertSame($this->engine->step(), $this->storedStep($secret));
    }

    #[Group('req-10.3')]
    public function test_10_3_the_matched_step_is_stored_per_secret_under_an_hmac_for_300_seconds(): void
    {
        $provider = $this->provider();
        $secret = self::secret(2);
        $other = self::secret(3);
        $step = $this->engine->step();

        $this->assertTrue($provider->verify($secret, Totp::codeAtStep($secret, $step + 1)));

        // The MATCHED step (N + 1), not the current one, under totp-step: + HMAC-SHA256(secret, app key).
        $key = 'totp-step:'.hash_hmac('sha256', $secret, (string) config('app.key'));
        $this->assertSame($key, $provider->cacheKey($secret));
        $this->assertSame($step + 1, Cache::store('database')->get($key));

        // In the database store, not the default (array) one, and the secret is nowhere in it.
        $this->assertNull(Cache::store('array')->get($key));
        $rows = DB::table('cache')->get();
        $this->assertCount(1, $rows);
        $this->assertStringNotContainsString($secret, json_encode($rows, JSON_THROW_ON_ERROR));
        $this->assertSame(now()->getTimestamp() + 300, (int) $rows[0]->expiration);

        // Another account's secret has its own record.
        $this->assertTrue($provider->verify($other, Totp::codeForSecret($other)));
        $this->assertSame($step, $this->storedStep($other));
        $this->assertSame($step + 1, $this->storedStep($secret));

        // After 300 seconds the record is gone (by then every code it covered is out of the window).
        $this->travel(301)->seconds();
        $this->assertNull(Cache::store('database')->get($key));
    }

    #[Group('req-2.8')]
    public function test_2_8_anything_but_six_digits_is_refused_before_it_is_checked(): void
    {
        $provider = $this->provider();
        $secret = self::secret(4);
        $valid = Totp::codeForSecret($secret);

        foreach ([$valid."\n", ' '.$valid, $valid.' ', substr($valid, 0, 5), $valid.'1', '', 'abcdef', (int) $valid, null, [$valid]] as $code) {
            $this->assertFalse($provider->verify($secret, $code), json_encode($code));
        }

        $this->assertFalse($provider->verify('', $valid), 'No secret.');
        $this->assertNull($this->storedStep($secret), 'Nothing was recorded.');

        $this->assertTrue($provider->verify($secret, $valid), 'Control: the exact code is accepted.');
    }

    #[Group('req-10.3')]
    #[Group('req-2.1')]
    public function test_10_3_secret_generation_and_qr_url_come_from_the_engine(): void
    {
        $provider = $this->provider();

        $this->assertSame(16, strlen($provider->generateSecretKey()));
        $this->assertSame(32, strlen($provider->generateSecretKey(32)));
        $this->assertMatchesRegularExpression('/\A[A-Z2-7]{16}\z/', $provider->generateSecretKey());
        $this->assertSame(
            $this->engine->getQRCodeUrl('Miner management', 'dana@example.com', self::secret(5)),
            $provider->qrCodeUrl('Miner management', 'dana@example.com', self::secret(5)),
        );
    }

    #[Group('req-10.3')]
    public function test_10_3_an_empty_application_key_fails_fast(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('application key is not set');

        new TotpReplayGuardProvider(new Google2FA, Cache::store('database'), '');
    }

    /**
     * Task 6a: two requests carrying the same code at the same moment. The second one finds the
     * first one's lock and is refused at once, before it can read the step the first one has not
     * stored yet.
     */
    #[Group('req-10.3')]
    #[Group('req-2.8')]
    public function test_10_3_a_valid_code_is_refused_while_another_request_holds_the_lock_for_the_secret(): void
    {
        $provider = $this->provider();
        $secret = self::secret(6);
        $code = Totp::codeForSecret($secret);

        // The concurrent request: the same lock name in the same (database) store, another owner.
        $held = Cache::store('database')->lock($provider->lockKey($secret), TotpReplayGuardProvider::LOCK_SECONDS);
        $this->assertTrue($held->get(), 'Precondition: the lock was free.');

        $this->assertFalse($provider->verify($secret, $code), 'A valid, fresh code is refused while the lock is held.');
        $this->assertNull($this->storedStep($secret), 'Nothing was recorded.');

        // The lock is per secret: another account is not held up.
        $other = self::secret(7);
        $this->assertTrue($provider->verify($other, Totp::codeForSecret($other)));

        $this->assertTrue($held->release());

        $this->assertTrue($provider->verify($secret, $code), 'The same code is accepted once the lock is free.');
        $this->assertSame($this->engine->step(), $this->storedStep($secret));
        $this->assertFalse($provider->verify($secret, $code), 'Then it is a replay.');
    }

    #[Group('req-10.3')]
    public function test_10_3_the_lock_is_named_by_the_hmac_and_released_after_every_verification(): void
    {
        $provider = $this->provider();
        $secret = self::secret(8);

        $this->assertSame('totp-lock:'.hash_hmac('sha256', $secret, (string) config('app.key')), $provider->lockKey($secret));

        $locks = [];
        $bindings = [];
        DB::listen(static function (QueryExecuted $query) use (&$locks, &$bindings): void {
            if (str_contains($query->sql, 'cache_locks')) {
                $locks[] = $query->sql;
                $bindings[] = $query->bindings;
            }
        });

        // Accepted, refused as a replay, refused as wrong: the lock was taken and is free after each.
        foreach (['accepted' => Totp::codeForSecret($secret), 'replay' => Totp::codeForSecret($secret), 'wrong' => Totp::invalidCodeForSecret($secret)] as $case => $code) {
            $locks = [];
            $this->assertSame($case === 'accepted', $provider->verify($secret, $code), $case);
            $this->assertNotSame([], $locks, $case.': the lock was taken in the database store.');
            $this->assertSame(0, DB::table('cache_locks')->count(), $case.': no lock is left behind.');
            $this->assertTrue(Cache::store('database')->lock($provider->lockKey($secret), 5)->get(fn (): bool => true), $case.': another request can take it.');
        }

        // A malformed code is refused before any lock is taken.
        $locks = [];
        $this->assertFalse($provider->verify($secret, 'abcdef'));
        $this->assertSame([], $locks);

        // The lock rows hold the HMAC, never the secret.
        $this->assertStringContainsString(hash_hmac('sha256', $secret, (string) config('app.key')), json_encode($bindings, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($secret, json_encode($bindings, JSON_THROW_ON_ERROR));
    }

    #[Group('req-10.3')]
    public function test_10_3_a_cache_store_that_cannot_take_locks_fails_fast(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot take locks');

        new TotpReplayGuardProvider(new Google2FA, new CacheRepository(Mockery::mock(Store::class)), 'test-key');
    }

    // ---------------------------------------------------------------------------------------------

    private function provider(): TwoFactorAuthenticationProvider
    {
        $this->engine = (new FixedClockGoogle2FA)->bindInto($this->app);

        return $this->app->make(TwoFactorAuthenticationProvider::class);
    }

    private function storedStep(string $secret): mixed
    {
        return Cache::store('database')->get('totp-step:'.hash_hmac('sha256', $secret, (string) config('app.key')));
    }

    private static function secret(int $seed): string
    {
        return substr(Base32::encodeUpperUnpadded(hash('sha256', 'minertest-replay-'.$seed, true)), 0, 32);
    }
}
