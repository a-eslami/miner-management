<?php

namespace Tests\Feature\AuthSmoke;

use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Validated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task 5: the `login` limiter on POST /login (1.7, 10.5) and its lockout log entries (NFR-11).
 *
 * Every attempt is made from a fresh browser with a fixed client IP, at a frozen time, so all
 * attempts fall into one window and travel() moves past it.
 */
final class LoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const IP = '198.51.100.1';

    private const OTHER_IP = '198.51.100.2';

    private const PASSWORD = 'violet-anchor-47-maple';

    /** @var list<class-string> authentication events seen since listenForAuthEvents() */
    private array $authEvents = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->freezeTime();
        $this->travelTo('2026-12-07 10:00:00 UTC');
    }

    #[Group('req-1.7')]
    #[Group('req-nfr11')]
    public function test_1_7_sixth_attempt_for_one_email_and_ip_in_a_minute_gets_429_without_checking_the_password(): void
    {
        $alice = User::factory()->create(['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        $bob = User::factory()->create(['email' => 'bob@example.com', 'password' => self::PASSWORD]);
        $logs = LogCapture::start();

        for ($i = 1; $i <= 5; $i++) {
            $this->attempt('alice@example.com', 'wrong-password-'.$i)
                ->assertRedirect('/login')
                ->assertSessionHasErrors(['email' => 'These credentials do not match our records.']);
        }

        $this->assertSame([], $logs->recordsWithMessage('security', SecurityLog::LOGIN_LOCKED_OUT), 'No lockout yet.');

        // The 6th attempt has the CORRECT password and different letter case: the key is
        // case-insensitive, and the password is never checked (no auth event at all).
        $this->listenForAuthEvents();
        $this->attempt('Alice@Example.COM', self::PASSWORD)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', '0')
            ->assertSeeText('Too many attempts. Try again in 60 seconds.');
        $this->assertGuest();
        $this->assertSame([], $this->authEvents, 'The password was not checked.');

        $records = $logs->recordsWithMessage('security', SecurityLog::LOGIN_LOCKED_OUT);
        $this->assertCount(1, $records);
        $this->assertSame([
            'event' => 'auth.login_locked_out',
            'user_id' => $alice->id,
            'ip' => self::IP,
            'route' => 'login.store',
            'method' => 'POST',
            'reason' => 'too_many_attempts',
        ], $records[0]->context);
        $logs->assertNothingContains('alice@example.com', 'Alice@Example.COM', self::PASSWORD, 'wrong-password-1');

        // The pair is limited, not the account or the address: alice from another IP and bob
        // from the same IP still sign in.
        $this->attempt('alice@example.com', self::PASSWORD, self::OTHER_IP)->assertRedirect('/miners');
        $this->assertAuthenticatedAs($alice);
        $this->attempt('bob@example.com', self::PASSWORD)->assertRedirect('/miners');
        $this->assertAuthenticatedAs($bob);

        // Still refused at +59 s; allowed once the minute has passed.
        $this->travel(59)->seconds();
        $this->attempt('alice@example.com', self::PASSWORD)->assertStatus(429);
        $this->assertGuest();

        $this->travel(2)->seconds();
        $this->attempt('alice@example.com', self::PASSWORD)->assertRedirect('/miners');
        $this->assertAuthenticatedAs($alice);
    }

    #[Group('req-1.7')]
    #[Group('req-nfr11')]
    public function test_nfr11_lockout_for_an_unknown_email_logs_no_user_id_and_never_the_email(): void
    {
        User::factory()->create(['email' => 'alice@example.com']);
        $logs = LogCapture::start();

        for ($i = 1; $i <= 5; $i++) {
            $this->attempt('Nobody@Example.com', 'guess-'.$i)->assertRedirect('/login');
        }

        $this->attempt('Nobody@Example.com', 'guess-6')->assertStatus(429);

        $records = $logs->recordsWithMessage('security', SecurityLog::LOGIN_LOCKED_OUT);
        $this->assertCount(1, $records);
        $this->assertNull($records[0]->context['user_id']);
        $this->assertSame(self::IP, $records[0]->context['ip']);
        $logs->assertNothingContains('nobody@example.com', 'Nobody@Example.com', 'guess-6');
    }

    #[Group('req-10.5')]
    #[Group('req-nfr11')]
    public function test_10_5_twenty_first_attempt_from_one_ip_across_email_addresses_gets_429(): void
    {
        $carol = User::factory()->create(['email' => 'carol@example.com', 'password' => self::PASSWORD]);
        $logs = LogCapture::start();

        // 20 attempts from one IP, 4 per email address, so the per-pair limit never refuses one.
        for ($i = 0; $i < 20; $i++) {
            $this->attempt(sprintf('user%d@example.com', intdiv($i, 4)), 'wrong-password')
                ->assertRedirect('/login')
                ->assertSessionHasErrors('email');
        }

        // The 21st uses an address not tried before, with the correct password: only the per-IP
        // limit can refuse it, and the password is not checked.
        $this->listenForAuthEvents();
        $this->attempt('carol@example.com', self::PASSWORD)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertHeader('X-RateLimit-Limit', '20');
        $this->assertGuest();
        $this->assertSame([], $this->authEvents, 'The password was not checked.');

        $records = $logs->recordsWithMessage('security', SecurityLog::LOGIN_LOCKED_OUT);
        $this->assertCount(1, $records);
        $this->assertSame($carol->id, $records[0]->context['user_id']);
        $this->assertSame(self::IP, $records[0]->context['ip']);
        $logs->assertNothingContains('carol@example.com', 'user0@example.com', self::PASSWORD);

        // Another client IP is not affected.
        $this->attempt('carol@example.com', self::PASSWORD, self::OTHER_IP)->assertRedirect('/miners');
        $this->assertAuthenticatedAs($carol);

        $this->travel(59)->seconds();
        $this->attempt('carol@example.com', self::PASSWORD)->assertStatus(429);

        $this->travel(2)->seconds();
        $this->attempt('carol@example.com', self::PASSWORD)->assertRedirect('/miners');
        $this->assertAuthenticatedAs($carol);
    }

    /** A malformed email field is a validation error, not a server error, and is still counted. */
    #[Group('req-1.7')]
    public function test_1_7_a_non_string_email_is_refused_with_a_validation_error(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->freshBrowser();
            $this->from('/login')
                ->withServerVariables(['REMOTE_ADDR' => self::IP])
                ->post('/login', ['email' => ['alice@example.com'], 'password' => 'x'])
                ->assertRedirect('/login')
                ->assertSessionHasErrors('email');
        }

        $this->freshBrowser();
        $this->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->post('/login', ['email' => ['alice@example.com'], 'password' => 'x'])
            ->assertStatus(429);
    }

    private function attempt(string $email, string $password, string $ip = self::IP): TestResponse
    {
        $this->freshBrowser();

        return $this->from('/login')
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $email, 'password' => $password]);
    }

    private function listenForAuthEvents(): void
    {
        $this->authEvents = [];

        Event::listen(
            [Attempting::class, Validated::class, Failed::class, Login::class],
            function (object $event): void {
                $this->authEvents[] = $event::class;
            },
        );
    }
}
