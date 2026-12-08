<?php

namespace App\Actions\Fortify;

use App\Support\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;

/**
 * Fortify's setup confirmation (POST /user/confirmed-two-factor-authentication, route
 * two-factor.confirm), plus a security log entry for every refused code (NFR-11).
 *
 * Fortify fires no event when a setup code is refused (only the sign-in challenge fires
 * TwoFactorAuthenticationFailed), so LogAuthenticationEvents never sees it. This subclass wraps
 * the parent: when the parent refuses the code with its ValidationException, it writes one
 * `auth.two_factor_failed` entry with reason `invalid_code` and the account's ID, then rethrows the
 * same exception, so the response and error bag are Fortify's. The code is never logged.
 *
 * The parent refuses an empty code, a code that does not verify (including a replayed one, ADR-30)
 * and a request with no pending secret, all with the same exception; each is one log entry.
 *
 * Bound in AppServiceProvider with bind(), never singleton(): Fortify's
 * ConfirmedTwoFactorAuthenticationController receives the action by method injection, which
 * resolves it from the container on each request, with the current 2FA provider.
 */
final class ConfirmTwoFactorAuthentication extends FortifyConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  string  $code
     *
     * @throws ValidationException when the code is refused
     */
    public function __invoke($user, #[\SensitiveParameter] $code): void
    {
        try {
            parent::__invoke($user, $code);
        } catch (ValidationException $e) {
            SecurityLog::record(SecurityLog::TWO_FACTOR_FAILED, 'invalid_code', userId: self::id($user));

            throw $e;
        }
    }

    /** The account's ID, or null when there is none. */
    private static function id(mixed $user): ?int
    {
        $id = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }
}
