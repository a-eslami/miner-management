<?php

namespace App\Actions\Fortify;

use App\Support\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;
use Laravel\Fortify\Actions\ConfirmPassword as FortifyConfirmPassword;

/**
 * 10.11, NFR-11, ADR-37: Fortify's password confirmation check, plus a security log entry for
 * every wrong password.
 *
 * Fortify's ConfirmablePasswordController (POST /user/confirm-password) resolves this action with
 * app(ConfirmPassword::class); FortifyServiceProvider binds Fortify's class to this one. The check is
 * SessionGuard::validate(), which fires no Failed event, so the LogAuthenticationEvents listener
 * never sees a wrong password here.
 *
 * The entry holds the account ID and a fixed reason code; SecurityLog adds the client IP, route
 * name and method. The submitted password is never logged.
 *
 * A request whose password field is not a string is refused by the controller's validation before
 * this runs: no password is checked, so nothing is logged. It still counts towards the
 * password-confirm limiter, which runs as route middleware before the controller.
 */
class ConfirmPassword extends FortifyConfirmPassword
{
    /**
     * @param  mixed  $user
     * @return bool
     */
    public function __invoke(StatefulGuard $guard, $user, ?string $password = null)
    {
        $confirmed = (bool) parent::__invoke($guard, $user, $password);

        if (! $confirmed) {
            SecurityLog::record(SecurityLog::PASSWORD_CONFIRM_FAILED, 'invalid_credentials', userId: self::id($user));
        }

        return $confirmed;
    }

    /** The account's ID, or null when there is none (the route is behind auth, so never). */
    private static function id(mixed $user): ?int
    {
        $id = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }
}
