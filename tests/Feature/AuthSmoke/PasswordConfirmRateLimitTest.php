<?php

namespace Tests\Feature\AuthSmoke;

use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task F1: the `password-confirm` limiter on POST /user/confirm-password and the failure log
 * (10.11, NFR-11, ADR-37).
 *
 * Every attempt is made at a frozen time from a fixed client IP, so all attempts fall into one
 * window and travel() moves past it. A counting hasher wraps the real one, so a test can see
 * whether the password was checked at all.
 */
final class PasswordConfirmRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const IP = '198.51.100.31';

    private const PASSWORD = 'cobalt-meadow-62-ferry';

    /** Never anyone's password: it must not appear in any log record. */
    private const WRONG = 'Wr0ng-Confirm-Guess-';

    private const CONFIRM = '/user/confirm-password';

    /** @var object{checks: int} */
    private object $hashes;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->freezeTime();
        $this->travelTo('2026-12-08 10:00:00 UTC');
    }

    #[Group('req-10.11')]
    public function test_10_11_the_limiter_is_five_per_minute_keyed_by_user_id(): void
    {
        $user = User::factory()->create()->fresh();
        $limiter = RateLimiter::limiter('password-confirm');
        $this->assertNotNull($limiter);

        $request = request();
        $request->setUserResolver(static fn () => $user);
        $limit = $limiter($request);

        $this->assertSame(5, $limit->maxAttempts);
        $this->assertSame(60, $limit->decaySeconds);
        $this->assertSame('password-confirm:'.$user->id, $limit->key);
    }

    #[Group('req-nfr11')]
    #[Group('req-10.11')]
    public function test_10_11_each_wrong_password_is_logged_once_and_the_sixth_attempt_gets_429_without_checking_the_password(): void
    {
        $user = $this->createUser('erin@example.com');
        $this->countHasherChecks();
        $logs = LogCapture::start();

        for ($i = 1; $i <= 5; $i++) {
            $this->confirm($user, self::WRONG.$i)
                ->assertRedirect(self::CONFIRM)
                ->assertSessionHasErrors('password')
                ->assertSessionMissing('auth.password_confirmed_at');

            $failed = $logs->recordsWithMessage('security', SecurityLog::PASSWORD_CONFIRM_FAILED);
            $this->assertCount($i, $failed, "Exactly one line for wrong password {$i}.");
            $this->assertSame([
                'event' => 'auth.password_confirm_failed',
                'user_id' => $user->id,
                'ip' => self::IP,
                'route' => 'password.confirm.store',
                'method' => 'POST',
                'reason' => 'invalid_credentials',
            ], $failed[$i - 1]->context);
        }

        $this->assertSame(5, $this->hashes->checks, 'Positive control: the spy sees each password check.');
        $this->assertSame([], $logs->recordsWithMessage('security', SecurityLog::PASSWORD_CONFIRM_LOCKED_OUT), 'No lockout yet.');

        // The 6th attempt has the CORRECT password: it is refused before the controller, so the
        // password is never checked and no confirmation is stored.
        $this->confirm($user, self::PASSWORD)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', '0')
            ->assertSessionMissing('auth.password_confirmed_at');

        $this->assertSame(5, $this->hashes->checks, 'The password was not checked.');
        $this->assertCount(5, $logs->recordsWithMessage('security', SecurityLog::PASSWORD_CONFIRM_FAILED), 'No failure line for the refused attempt.');

        $lockouts = $logs->recordsWithMessage('security', SecurityLog::PASSWORD_CONFIRM_LOCKED_OUT);
        $this->assertCount(1, $lockouts);
        $this->assertSame([
            'event' => 'auth.password_confirm_locked_out',
            'user_id' => $user->id,
            'ip' => self::IP,
            'route' => 'password.confirm.store',
            'method' => 'POST',
            'reason' => 'too_many_attempts',
        ], $lockouts[0]->context);

        // NFR-11: neither the wrong passwords nor the right one is ever logged.
        $logs->assertNothingContains(self::PASSWORD, self::WRONG, 'erin@example.com');

        // Still refused at +59 s; allowed once the minute has passed.
        $this->travel(59)->seconds();
        $this->confirm($user, self::PASSWORD)->assertStatus(429);
        $this->assertSame(5, $this->hashes->checks);

        $this->travel(2)->seconds();
        $this->confirm($user, self::PASSWORD)
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('auth.password_confirmed_at', now()->unix());
        $this->assertSame(6, $this->hashes->checks);
        $this->assertCount(5, $logs->recordsWithMessage('security', SecurityLog::PASSWORD_CONFIRM_FAILED), 'A right password is not a failure.');
    }

    #[Group('req-10.11')]
    public function test_10_11_the_limit_is_per_account_and_counts_right_passwords_too(): void
    {
        $erin = $this->createUser('erin@example.com');
        $finn = $this->createUser('finn@example.com');

        for ($i = 1; $i <= 5; $i++) {
            $this->confirm($erin, self::PASSWORD)->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->confirm($erin, self::PASSWORD)->assertStatus(429);

        // Another account from the same IP is not affected.
        $this->confirm($finn, self::PASSWORD)
            ->assertRedirect()
            ->assertSessionHas('auth.password_confirmed_at', now()->unix());
    }

    #[Group('req-10.11')]
    public function test_10_11_a_guest_is_sent_to_sign_in_and_not_counted(): void
    {
        $user = $this->createUser('erin@example.com');

        for ($i = 1; $i <= 6; $i++) {
            $this->freshBrowser();
            $this->withServerVariables(['REMOTE_ADDR' => self::IP])
                ->post(self::CONFIRM, ['password' => self::PASSWORD])
                ->assertRedirect('/login');
        }

        $this->confirm($user, self::PASSWORD)->assertRedirect()->assertSessionHasNoErrors();
    }

    private function createUser(string $email): User
    {
        return User::factory()->create(['email' => $email, 'password' => self::PASSWORD])->fresh();
    }

    /** POST /user/confirm-password from a fresh browser signed in as the user. */
    private function confirm(User $user, string $password): TestResponse
    {
        $this->freshBrowser();

        return $this->actingAs($user)
            ->from(self::CONFIRM)
            ->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->post(self::CONFIRM, ['password' => $password]);
    }

    /**
     * Wrap the hasher in one that counts check() calls. The users are created first (the
     * "hashed" cast uses the real hasher's other methods), and the guards are forgotten so the
     * user provider is built again with the wrapper.
     */
    private function countHasherChecks(): void
    {
        $this->hashes = (object) ['checks' => 0];
        $counter = $this->hashes;
        $real = $this->app->make('hash');

        $spy = new class($real, $counter) implements Hasher
        {
            public function __construct(private readonly Hasher $real, private readonly object $counter) {}

            public function info($hashedValue)
            {
                return $this->real->info($hashedValue);
            }

            public function make($value, array $options = [])
            {
                return $this->real->make($value, $options);
            }

            public function check($value, $hashedValue, array $options = [])
            {
                $this->counter->checks++;

                return $this->real->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->real->needsRehash($hashedValue, $options);
            }

            /** @param  array<int, mixed>  $arguments */
            public function __call(string $method, array $arguments): mixed
            {
                return $this->real->{$method}(...$arguments);
            }
        };

        $this->app->instance('hash', $spy);
        Hash::clearResolvedInstance('hash');
        $this->app['auth']->forgetGuards();
    }
}
