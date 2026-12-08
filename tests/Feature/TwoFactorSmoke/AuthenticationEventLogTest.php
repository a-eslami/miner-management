<?php

namespace Tests\Feature\TwoFactorSmoke;

use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Listeners\LogAuthenticationEvents;
use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Http\Controllers\ConfirmedTwoFactorAuthenticationController;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * Task 6: the LogAuthenticationEvents listener (NFR-11). Each event writes exactly one `security`
 * record with the event name, the user ID when the account exists, the client IP, the route name,
 * the method and a fixed reason code, and nothing else: no password, no submitted email of an
 * unknown account, no code, secret or recovery code (TS8 5g).
 */
final class AuthenticationEventLogTest extends TestCase
{
    use InteractsWithTwoFactor;
    use RefreshDatabase;

    private const UNKNOWN_EMAIL = 'nobody-here-7@example.net';

    private const WRONG_PASSWORD = 'Wrong-Password-For-Log-Test-93';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactor();
    }

    /** Registered once, explicitly: event discovery must not add the listener a second time. */
    #[Group('req-nfr11')]
    public function test_nfr11_the_listener_is_registered_exactly_once_per_event(): void
    {
        $events = [
            Failed::class,
            TwoFactorAuthenticationFailed::class,
            RecoveryCodeReplaced::class,
            TwoFactorAuthenticationEnabled::class,
            TwoFactorAuthenticationConfirmed::class,
            TwoFactorAuthenticationDisabled::class,
            RecoveryCodesGenerated::class,
        ];

        $this->assertSame($events, array_keys((new LogAuthenticationEvents)->subscribe(app('events'))));

        foreach ($events as $event) {
            $this->assertCount(1, $this->listenerEntriesFor($event), $event);
        }
    }

    #[Group('req-nfr11')]
    #[Group('req-1.6')]
    public function test_nfr11_failed_sign_in_of_an_unknown_email_is_logged_without_the_email_or_password(): void
    {
        $logs = LogCapture::start();

        $this->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->post('/login', ['email' => self::UNKNOWN_EMAIL, 'password' => self::WRONG_PASSWORD])
            ->assertSessionHasErrors('email');

        $record = $this->onlySecurityRecord($logs, SecurityLog::LOGIN_FAILED);
        $this->assertSame([
            'event' => 'auth.login_failed',
            'user_id' => null,
            'ip' => self::IP,
            'route' => 'login.store',
            'method' => 'POST',
            'reason' => 'invalid_credentials',
        ], $record->context);

        $logs->assertNothingContains(self::UNKNOWN_EMAIL, 'nobody-here-7', self::WRONG_PASSWORD);
    }

    #[Group('req-nfr11')]
    public function test_nfr11_failed_sign_in_of_an_existing_account_is_logged_with_its_id_only(): void
    {
        $user = $this->createUserWithTwoFactor('frank@example.com');
        $logs = LogCapture::start();

        $this->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->post('/login', ['email' => 'frank@example.com', 'password' => self::WRONG_PASSWORD])
            ->assertSessionHasErrors('email');

        $record = $this->onlySecurityRecord($logs, SecurityLog::LOGIN_FAILED);
        $this->assertSame($user->id, $record->context['user_id']);
        $this->assertSame('invalid_credentials', $record->context['reason']);
        $logs->assertNothingContains('frank@example.com', self::WRONG_PASSWORD, self::PASSWORD);
    }

    #[Group('req-nfr11')]
    #[Group('req-2.7')]
    public function test_nfr11_failed_second_factor_is_logged_with_the_field_but_not_the_value(): void
    {
        $user = $this->createUserWithTwoFactor();
        $all = LogCapture::start();
        $this->signInWithPassword($user);
        $invalid = Totp::invalidCode($user);
        $logs = LogCapture::start();

        $this->challenge(['code' => $invalid])->assertSessionHasErrors('code');

        $record = $this->onlySecurityRecord($logs, SecurityLog::TWO_FACTOR_FAILED);
        $this->assertSame([
            'event' => 'auth.two_factor_failed',
            'user_id' => $user->id,
            'ip' => self::IP,
            'route' => 'two-factor.login.store',
            'method' => 'POST',
            'reason' => 'invalid_code',
        ], $record->context);

        // A wrong recovery code: its own reason.
        $logs = LogCapture::start();
        $this->challenge(['recovery_code' => 'wrongcode1-wrongcode2'])->assertSessionHasErrors('recovery_code');

        $record = $this->onlySecurityRecord($logs, SecurityLog::TWO_FACTOR_FAILED);
        $this->assertSame('invalid_recovery_code', $record->context['reason']);
        $this->assertSame($user->id, $record->context['user_id']);

        // A valid code signs in and logs nothing (NFR-11 lists failures only).
        $logs = LogCapture::start();
        $this->challenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertSame([], $logs->records('security'));

        // The password step logged nothing either, and no record holds a value.
        $this->assertCount(2, $all->records('security'));
        $all->assertNothingContains($invalid, 'wrongcode1', Totp::secret($user), Totp::code($user), self::PASSWORD, $user->email, ...$user->recoveryCodes());
    }

    #[Group('req-nfr11')]
    #[Group('req-2.9')]
    public function test_nfr11_sign_in_with_a_recovery_code_is_logged_without_the_code(): void
    {
        $user = $this->createUserWithTwoFactor();
        $codes = $user->recoveryCodes();
        $this->signInWithPassword($user);
        $logs = LogCapture::start();

        $this->challenge(['recovery_code' => $codes[2]])->assertRedirect('/miners');

        $record = $this->onlySecurityRecord($logs, SecurityLog::RECOVERY_CODE_USED);
        $this->assertSame([
            'event' => 'auth.recovery_code_used',
            'user_id' => $user->id,
            'ip' => self::IP,
            'route' => 'two-factor.login.store',
            'method' => 'POST',
            'reason' => null,
        ], $record->context);

        $logs->assertNothingContains(...$codes, ...$user->refresh()->recoveryCodes());
        $logs->assertNothingContains(Totp::secret($user));
    }

    #[Group('req-nfr11')]
    #[Group('req-2.11')]
    public function test_nfr11_enabling_confirming_regenerating_and_disabling_2fa_are_each_logged_once(): void
    {
        $user = $this->createUser();
        $this->actingWithRecentPassword($user)->withServerVariables(['REMOTE_ADDR' => self::IP]);
        $from = $this->from('/settings/two-factor');

        $steps = [
            SecurityLog::TWO_FACTOR_ENABLED => ['two-factor.enable', 'POST', fn () => $from->post('/user/two-factor-authentication')],
            SecurityLog::TWO_FACTOR_CONFIRMED => ['two-factor.confirm', 'POST', fn () => $from->post('/user/confirmed-two-factor-authentication', ['code' => Totp::code($user)])],
            SecurityLog::RECOVERY_CODES_REGENERATED => ['two-factor.regenerate-recovery-codes', 'POST', fn () => $from->post('/user/two-factor-recovery-codes')],
            SecurityLog::TWO_FACTOR_DISABLED => ['two-factor.disable', 'DELETE', fn () => $from->delete('/user/two-factor-authentication')],
        ];

        $secrets = [];

        foreach ($steps as $event => [$route, $method, $send]) {
            $logs = LogCapture::start();
            $send()->assertRedirect('/settings/two-factor')->assertSessionHasNoErrors();

            $record = $this->onlySecurityRecord($logs, $event);
            $this->assertSame([
                'event' => $event,
                'user_id' => $user->id,
                'ip' => self::IP,
                'route' => $route,
                'method' => $method,
                'reason' => null,
            ], $record->context);

            $user->refresh();

            if ($user->two_factor_secret !== null) {
                $secrets[] = Totp::secret($user);
                array_push($secrets, ...$user->recoveryCodes());
            }

            if ($secrets !== []) {
                $logs->assertNothingContains(...$secrets);
            }
        }

        $this->assertGreaterThan(8, count($secrets), 'The secret and both sets of recovery codes were checked.');
        $this->assertFalse($user->hasEnabledTwoFactorAuthentication());
    }

    /** Task 6a: Fortify fires no event for a refused setup code, so the app's action logs it. */
    #[Group('req-nfr11')]
    public function test_nfr11_fortify_resolves_the_logging_setup_confirmation_action_from_the_container(): void
    {
        $first = $this->app->make(FortifyConfirmTwoFactorAuthentication::class);

        $this->assertInstanceOf(ConfirmTwoFactorAuthentication::class, $first);
        $this->assertNotSame($first, $this->app->make(FortifyConfirmTwoFactorAuthentication::class), 'bind(), not singleton().');

        // Fortify's controller takes the action by method injection, which the container resolves.
        $parameter = (new \ReflectionMethod(ConfirmedTwoFactorAuthenticationController::class, 'store'))->getParameters()[1];
        $this->assertSame(FortifyConfirmTwoFactorAuthentication::class, (string) $parameter->getType());
        $this->assertSame(
            ConfirmedTwoFactorAuthenticationController::class.'@store',
            app('router')->getRoutes()->getByName('two-factor.confirm')?->getActionName(),
        );
    }

    #[Group('req-nfr11')]
    #[Group('req-2.3')]
    public function test_nfr11_each_wrong_setup_confirmation_code_is_logged_once_without_the_code(): void
    {
        $user = $this->createUser();
        $this->actingWithRecentPassword($user)->withServerVariables(['REMOTE_ADDR' => self::IP]);
        $this->from('/settings/two-factor')->post('/user/two-factor-authentication')->assertSessionHasNoErrors();

        $secret = Totp::secret($user);
        $invalid = Totp::invalidCode($user);
        $all = LogCapture::start();

        // A wrong code, a malformed code and an empty one: one record each, and 2FA stays off.
        foreach ([$invalid, '12345', ''] as $code) {
            $logs = LogCapture::start();

            $this->from('/settings/two-factor')
                ->post('/user/confirmed-two-factor-authentication', ['code' => $code])
                ->assertRedirect('/settings/two-factor')
                ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code');

            $record = $this->onlySecurityRecord($logs, SecurityLog::TWO_FACTOR_FAILED);
            $this->assertSame([
                'event' => 'auth.two_factor_failed',
                'user_id' => $user->id,
                'ip' => self::IP,
                'route' => 'two-factor.confirm',
                'method' => 'POST',
                'reason' => 'invalid_code',
            ], $record->context, json_encode($code));
            $this->assertNull($user->refresh()->two_factor_confirmed_at);
        }

        // The right code confirms 2FA and writes no failure: only the confirmation.
        $logs = LogCapture::start();
        $valid = Totp::code($user);
        $this->from('/settings/two-factor')
            ->post('/user/confirmed-two-factor-authentication', ['code' => $valid])
            ->assertSessionHasNoErrors();

        $this->assertSame([], $logs->recordsWithMessage('security', SecurityLog::TWO_FACTOR_FAILED));
        $this->onlySecurityRecord($logs, SecurityLog::TWO_FACTOR_CONFIRMED);
        $this->assertTrue($user->refresh()->hasEnabledTwoFactorAuthentication());

        // The same code again is a replay (ADR-30): refused and logged like any wrong code.
        $logs = LogCapture::start();
        $this->from('/settings/two-factor')
            ->post('/user/confirmed-two-factor-authentication', ['code' => $valid])
            ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code');
        $this->assertSame('invalid_code', $this->onlySecurityRecord($logs, SecurityLog::TWO_FACTOR_FAILED)->context['reason']);

        $this->assertCount(5, $all->records('security'), '3 failures, 1 confirmation, 1 replay.');
        $all->assertNothingContains($invalid, $valid, $secret, self::PASSWORD, ...$user->recoveryCodes());
    }

    // ---------------------------------------------------------------------------------------------

    /** The only record on the security channel, which must be the given event. */
    private function onlySecurityRecord(LogCapture $logs, string $event): LogRecord
    {
        $records = $logs->records('security');

        $this->assertCount(1, $records, 'Exactly one security record: '.implode(', ', array_map(
            static fn (LogRecord $record): string => $record->message,
            $records,
        )));
        $this->assertSame($event, $records[0]->message);
        $this->assertSame(SecurityLog::CONTEXT_KEYS, array_merge(array_keys($records[0]->context), ['miner_id']));

        return $records[0];
    }

    /**
     * The registered listeners for an event that come from LogAuthenticationEvents.
     *
     * @return list<string>
     */
    private function listenerEntriesFor(string $event): array
    {
        $raw = (fn () => $this->listeners[$event] ?? [])->call(app('events'));

        return array_values(array_filter(
            array_map(static fn ($listener): string => is_array($listener) ? implode('@', $listener) : (is_string($listener) ? $listener : ''), $raw),
            static fn (string $listener): bool => str_starts_with($listener, LogAuthenticationEvents::class),
        ));
    }
}
