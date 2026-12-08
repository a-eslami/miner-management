<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Fortify;
use ParagonIE\ConstantTime\Base32;

/**
 * Readers of the second-factor state that the replay, recovery code and challenge limit tests
 * assert on (task 12b; 2.8-2.10, 10.3, 10.4; design TS3, TS4, ADR-30).
 *
 * The replay record and lock are read where ADR-30 puts them, computed here from the secret and
 * the application key, not through the provider's own helpers: the database cache store, keys
 * "totp-step:" and "totp-lock:" + HMAC-SHA256(secret, app key).
 *
 * Use with TwoFactorScenarios (Carbon frozen, fixed-clock TOTP engine bound). No constants, so it
 * composes with that trait.
 */
trait InspectsSecondFactor
{
    /**
     * The second-factor events seen since forgetSecondFactorEvents(): a code or recovery code that
     * was checked fires TwoFactorAuthenticationFailed, or ValidTwoFactorAuthenticationCodeProvided
     * and Login (plus RecoveryCodeReplaced for a recovery code). A request refused before the
     * check fires none of them.
     *
     * @var list<class-string>
     */
    protected array $secondFactorEvents = [];

    /** Listen for the events of a checked second factor (Event::listen, never Event::fake). */
    protected function recordSecondFactorEvents(): void
    {
        Event::listen(
            [TwoFactorAuthenticationFailed::class, ValidTwoFactorAuthenticationCodeProvided::class, RecoveryCodeReplaced::class, Login::class],
            function (object $event): void {
                $this->secondFactorEvents[] = $event::class;
            },
        );
    }

    protected function forgetSecondFactorEvents(): void
    {
        $this->secondFactorEvents = [];
    }

    /**
     * Replace the user's TOTP secret with a fixed one derived from the seed, stored as Fortify
     * stores it, so the codes of every step are the same on every run (no chance collisions
     * between the codes of neighbouring steps).
     *
     * @return string the plain secret
     */
    protected function useFixedSecret(User $user, int $seed): string
    {
        $secret = substr(Base32::encodeUpperUnpadded(hash('sha256', 'minertest-12b-secret-'.$seed, true)), 0, 32);

        $user->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret)])->save();

        return $secret;
    }

    /** The time step last accepted for this secret, as the replay guard stored it, or null. */
    protected function storedStep(string $secret): mixed
    {
        return Cache::store('database')->get('totp-step:'.$this->secretHmac($secret));
    }

    /**
     * The replay guard's lock for this secret, as another request would take it: the same name in
     * the same (database) store, another owner.
     */
    protected function replayLock(string $secret): Lock
    {
        return Cache::store('database')->lock('totp-lock:'.$this->secretHmac($secret), 5);
    }

    /**
     * The recovery codes as the database holds them now, decrypted from the raw column (never a
     * model that may be stale).
     *
     * @return list<string>
     */
    protected function recoveryCodesAtRest(User $user): array
    {
        $raw = DB::table('users')->where('id', $user->id)->value('two_factor_recovery_codes');
        $this->assertIsString($raw, 'The user has recovery codes.');

        $codes = json_decode(Fortify::currentEncrypter()->decrypt($raw), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($codes);

        return $codes;
    }

    private function secretHmac(string $secret): string
    {
        $key = (string) config('app.key');
        $this->assertNotSame('', $key, 'The application key is set.');

        return hash_hmac('sha256', $secret, $key);
    }
}
