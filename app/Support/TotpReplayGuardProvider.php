<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;

/**
 * Fortify's 2FA provider with a TOTP replay guard (ADR-30; 2.8, 10.3; threat TH15).
 *
 * Fortify's own provider remembers md5(code) for 60 seconds and stores the current time step, so a
 * code for the next step can be used again (design TS8 5b). This one remembers, per secret (one
 * secret per account), the time step that the last ACCEPTED code matched, and accepts a code only
 * when it matches a later step. It applies wherever Fortify checks a TOTP code through the
 * contract: the sign-in challenge (TwoFactorLoginRequest::hasValidCode) and the setup confirmation
 * (ConfirmTwoFactorAuthentication).
 *
 * The step is kept in the database cache store, named explicitly so it never falls back to the
 * default store, under "totp-step:" + HMAC-SHA256(secret, app key). Neither the secret nor the
 * code is ever stored, logged or put in an exception message. 300 seconds outlive every code the
 * window can accept (the previous, current and next 30-second steps).
 *
 * Reading the last step, checking the code and storing the new step happen under a short lock
 * per secret ("totp-lock:" + the same HMAC) in the same store. A request that cannot take the lock
 * at once is refused, never queued: two requests carrying the same code at the same moment cannot
 * both read the old step and both pass (task 6a).
 *
 * Registered with singleton() in AppServiceProvider and given the container's Google2FA, so the
 * tests' fixed-clock engine (FixedClockGoogle2FA::bindInto) replaces the clock (TS8 5a).
 */
final class TotpReplayGuardProvider implements TwoFactorAuthenticationProvider
{
    /** Codes are accepted for the previous, current and next 30-second step (TS8 5c). */
    public const WINDOW = 1;

    /** How long the last accepted step is remembered, in seconds. */
    public const TTL = 300;

    public const KEY_PREFIX = 'totp-step:';

    public const LOCK_PREFIX = 'totp-lock:';

    /**
     * How long a lock lives, in seconds, if the request holding it dies before releasing it.
     * A verification takes milliseconds; it is released in a finally block in every other case.
     */
    public const LOCK_SECONDS = 5;

    private readonly LockProvider $locks;

    /**
     * @param  Repository  $store  the database cache store
     * @param  string  $hmacKey  the application key, which keys the HMAC of the secret
     *
     * @throws RuntimeException when the application key is empty (an unkeyed hash would let anyone
     *                          with the cache table test guesses of a secret), or when the store
     *                          cannot take locks
     */
    public function __construct(
        private readonly Google2FA $engine,
        private readonly Repository $store,
        #[\SensitiveParameter] private readonly string $hmacKey,
    ) {
        if ($hmacKey === '') {
            throw new RuntimeException('TotpReplayGuardProvider: the application key is not set.');
        }

        $locks = $store->getStore();

        if (! $locks instanceof LockProvider) {
            throw new RuntimeException('TotpReplayGuardProvider: the cache store cannot take locks.');
        }

        $this->locks = $locks;
    }

    /**
     * Generate a new secret key. Fortify's EnableTwoFactorAuthentication passes the length
     * (config "fortify-options.two-factor-authentication.secret-length", default 16), as it does
     * to its own provider.
     */
    public function generateSecretKey(int $secretLength = 16): string
    {
        return $this->engine->generateSecretKey($secretLength);
    }

    /**
     * The otpauth:// URL that the QR code encodes.
     *
     * @param  string  $companyName
     * @param  string  $companyEmail
     * @param  string  $secret
     */
    public function qrCodeUrl($companyName, $companyEmail, $secret): string
    {
        return $this->engine->getQRCodeUrl($companyName, $companyEmail, $secret);
    }

    /**
     * Accept the code only if it matches a time step within the window that is later than the
     * last step accepted for this secret; then remember the step it matched. Refused, without
     * checking the code, while another request holds the lock for this secret.
     *
     * @param  string  $secret  the decrypted TOTP secret
     * @param  string  $code  the submitted code
     */
    public function verify(#[\SensitiveParameter] $secret, #[\SensitiveParameter] $code): bool
    {
        if (! is_string($secret) || $secret === '' || ! is_string($code) || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return false;
        }

        $hash = $this->hash($secret);
        $lock = $this->locks->lock(self::LOCK_PREFIX.$hash, self::LOCK_SECONDS);

        // Not acquired: another request is checking a code for this account right now. Waiting
        // would only let a replayed code be checked after the first one was recorded, so refuse.
        if (! $lock->get()) {
            return false;
        }

        try {
            $key = self::KEY_PREFIX.$hash;
            $last = $this->store->get($key);

            // verifyKeyNewer() returns true instead of the step when the old step is null, so 0
            // stands for "nothing accepted yet" (TS8 5c). With an old step it searches only later
            // steps and returns the step the code matched, or false.
            $step = $this->engine->verifyKeyNewer($secret, $code, is_int($last) ? $last : 0, self::WINDOW);

            if (! is_int($step)) {
                return false;
            }

            $this->store->put($key, $step, self::TTL);

            return true;
        } finally {
            $lock->release();
        }
    }

    /** The cache key for a secret: a keyed hash, so the secret cannot be read back from it. */
    public function cacheKey(#[\SensitiveParameter] string $secret): string
    {
        return self::KEY_PREFIX.$this->hash($secret);
    }

    /** The lock name for a secret, before the store adds its prefix. */
    public function lockKey(#[\SensitiveParameter] string $secret): string
    {
        return self::LOCK_PREFIX.$this->hash($secret);
    }

    private function hash(#[\SensitiveParameter] string $secret): string
    {
        return hash_hmac('sha256', $secret, $this->hmacKey);
    }
}
