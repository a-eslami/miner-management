<?php

namespace App\Listeners;

use App\Support\SecurityLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;

/**
 * Writes the authentication events of NFR-11 to the security log (design "Authentication event
 * log"). Sign-in and 2FA lockouts are logged by the limiter callbacks in AppServiceProvider,
 * because Fortify's Lockout event does not fire with route throttling (TS8 5e). A wrong password at
 * the password confirmation fires no event at all (SessionGuard::validate()), so it is logged by
 * App\Actions\Fortify\ConfirmPassword instead (10.11).
 *
 * Only the event name, the account ID and fixed reason codes are passed to SecurityLog, which adds
 * the client IP, route name and method. Some payloads carry secrets and are never read, copied or
 * serialised here (TS8 5g):
 *   - Failed::$credentials holds the submitted email and the plain password;
 *   - RecoveryCodeReplaced::$code is the recovery code that was just used.
 * For a failed sign-in, the user ID is logged only when the account exists; the email is never.
 *
 * Registered in AppServiceProvider with Event::subscribe(). The methods are deliberately not named
 * handle*(): event discovery would register them a second time and log every event twice.
 */
final class LogAuthenticationEvents
{
    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            Failed::class => 'onSignInFailed',
            TwoFactorAuthenticationFailed::class => 'onSecondFactorFailed',
            RecoveryCodeReplaced::class => 'onRecoveryCodeUsed',
            TwoFactorAuthenticationEnabled::class => 'onTwoFactorEnabled',
            TwoFactorAuthenticationConfirmed::class => 'onTwoFactorConfirmed',
            TwoFactorAuthenticationDisabled::class => 'onTwoFactorDisabled',
            RecoveryCodesGenerated::class => 'onRecoveryCodesGenerated',
        ];
    }

    /** A wrong password, or an email address with no account (then no user ID). */
    public function onSignInFailed(Failed $event): void
    {
        SecurityLog::record(SecurityLog::LOGIN_FAILED, 'invalid_credentials', userId: self::id($event->user));
    }

    /**
     * A refused code at the 2FA challenge. The reason names the field the request carried, as
     * Fortify's FailedTwoFactorLoginResponse decides which field gets the error; both when both
     * were sent (both were checked). The submitted value is never logged.
     */
    public function onSecondFactorFailed(TwoFactorAuthenticationFailed $event): void
    {
        $request = request();

        $reasons = array_keys(array_filter([
            'invalid_recovery_code' => $request->filled('recovery_code'),
            'invalid_code' => $request->filled('code'),
        ]));

        SecurityLog::record(SecurityLog::TWO_FACTOR_FAILED, $reasons !== [] ? $reasons : 'invalid_code', userId: self::id($event->user));
    }

    /** A sign-in with a recovery code, which Fortify has just replaced. */
    public function onRecoveryCodeUsed(RecoveryCodeReplaced $event): void
    {
        SecurityLog::record(SecurityLog::RECOVERY_CODE_USED, userId: self::id($event->user));
    }

    /** A secret was created; 2FA is pending until a code confirms it. */
    public function onTwoFactorEnabled(TwoFactorAuthenticationEnabled $event): void
    {
        SecurityLog::record(SecurityLog::TWO_FACTOR_ENABLED, userId: self::id($event->user));
    }

    public function onTwoFactorConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        SecurityLog::record(SecurityLog::TWO_FACTOR_CONFIRMED, userId: self::id($event->user));
    }

    public function onTwoFactorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        SecurityLog::record(SecurityLog::TWO_FACTOR_DISABLED, userId: self::id($event->user));
    }

    public function onRecoveryCodesGenerated(RecoveryCodesGenerated $event): void
    {
        SecurityLog::record(SecurityLog::RECOVERY_CODES_REGENERATED, userId: self::id($event->user));
    }

    /** The account's ID, or null when there is no account. */
    private static function id(mixed $user): ?int
    {
        $id = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }
}
