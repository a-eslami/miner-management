<?php

namespace Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Laravel\Fortify\Fortify;
use LogicException;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP codes for tests (design.md TS3).
 *
 * Codes come from the fixed-clock engine, so they never depend on the wall clock. Without an
 * explicit engine, the container's Google2FA is used and must be a FixedClockGoogle2FA bound with
 * FixedClockGoogle2FA::bindInto(): a real-clock engine would make tests flaky at step boundaries.
 */
final class Totp
{
    /** The window an invalid code is guaranteed to fail in: 4 steps either side (TS3). */
    public const INVALID_CODE_WINDOW = 4;

    /**
     * The user's plain TOTP secret, decrypted from the stored column as Fortify decrypts it. Reads
     * the raw attribute of a fresh copy, so a later cast on the column cannot double-decrypt.
     */
    public static function secret(Model $user): string
    {
        $model = $user->exists ? ($user->fresh() ?? $user) : $user;
        $encrypted = $model->getAttributes()['two_factor_secret'] ?? null;

        if (! is_string($encrypted) || $encrypted === '') {
            throw new LogicException('The user has no two_factor_secret.');
        }

        return Fortify::currentEncrypter()->decrypt($encrypted);
    }

    /** The current code for the user's secret on the fixed clock. */
    public static function code(Model $user, ?Google2FA $engine = null): string
    {
        return self::codeForSecret(self::secret($user), $engine);
    }

    public static function codeForSecret(string $secret, ?Google2FA $engine = null): string
    {
        return self::engine($engine)->getCurrentOtp($secret);
    }

    /** The code for an explicit time step, independent of any clock. */
    public static function codeAtStep(string $secret, int $step, ?Google2FA $engine = null): string
    {
        return self::engine($engine)->oathTotp($secret, $step);
    }

    /**
     * A well-formed 6-digit code that does not verify for the user's secret within 4 steps either
     * side of the fixed clock. Never a fixed value such as 000000, which could be valid by chance.
     */
    public static function invalidCode(Model $user, ?Google2FA $engine = null): string
    {
        return self::invalidCodeForSecret(self::secret($user), $engine);
    }

    public static function invalidCodeForSecret(string $secret, ?Google2FA $engine = null): string
    {
        $engine = self::engine($engine);
        $candidate = (int) $engine->getCurrentOtp($secret);

        // At most 2 * 4 + 1 codes are valid in the window, so this ends within 10 tries.
        for ($try = 0; $try < 1_000_000; $try++) {
            $code = str_pad((string) (($candidate + $try) % 1_000_000), 6, '0', STR_PAD_LEFT);

            if (! $engine->verifyKey($secret, $code, self::INVALID_CODE_WINDOW)) {
                return $code;
            }
        }

        throw new LogicException('No invalid TOTP code found.');
    }

    private static function engine(?Google2FA $engine): Google2FA
    {
        $engine ??= app(Google2FA::class);

        if (! $engine instanceof FixedClockGoogle2FA) {
            throw new LogicException(
                'Totp needs the fixed-clock engine: call (new FixedClockGoogle2FA)->bindInto($this->app) first, or pass an engine.'
            );
        }

        return $engine;
    }
}
