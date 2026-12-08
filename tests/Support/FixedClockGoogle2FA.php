<?php

namespace Tests\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Container\Container;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use LogicException;
use PragmaRX\Google2FA\Google2FA;

/**
 * A google2fa engine whose clock is a settable TOTP time step (design.md TS3).
 *
 * google2fa reads time() (Google2FA::getTimestamp), so Carbon's travel() does not move it. Every
 * code generated or verified through this engine uses $this->step instead.
 *
 * bindInto() makes the application's 2FA provider use this engine, whichever provider is bound:
 * Fortify's default (FortifyServiceProvider builds it from the container's Google2FA) or the
 * replay-guard provider of ADR-30, provided that one also receives Google2FA from the container.
 */
final class FixedClockGoogle2FA extends Google2FA
{
    /** The reference instant of the test plan (TS0, TS3). */
    public const DEFAULT_TIME = '2026-12-07 10:00:00 UTC';

    private int $step;

    public function __construct(?int $step = null)
    {
        $this->step = $step ?? self::stepAt(self::DEFAULT_TIME);
    }

    /** An engine whose clock stands at the given instant. */
    public static function at(DateTimeInterface|string $time): self
    {
        return new self(self::stepAt($time));
    }

    /** The 30-second TOTP time step that contains the given instant. */
    public static function stepAt(DateTimeInterface|string|int $time): int
    {
        $seconds = match (true) {
            is_int($time) => $time,
            $time instanceof DateTimeInterface => $time->getTimestamp(),
            default => (new DateTimeImmutable($time, new DateTimeZone('UTC')))->getTimestamp(),
        };

        return intdiv($seconds, 30);
    }

    /** Overrides the real clock: the current time step. */
    public function getTimestamp(): int
    {
        return $this->step;
    }

    public function step(): int
    {
        return $this->step;
    }

    public function setStep(int $step): self
    {
        $this->step = $step;

        return $this;
    }

    /** Move the clock by whole 30-second steps (negative to go back). */
    public function advance(int $steps = 1): self
    {
        $this->step += $steps;

        return $this;
    }

    public function travelTo(DateTimeInterface|string $time): self
    {
        $this->step = self::stepAt($time);

        return $this;
    }

    /**
     * Make the application's 2FA provider use this engine.
     *
     * Registers this engine as the container's Google2FA and drops an already-resolved provider
     * singleton, so the provider binding is rebuilt with this engine on next use. The provider's
     * own binding is left as it is (it may be Fortify's or the app's), which is why it is not
     * re-bound here.
     */
    public function bindInto(Container $app): self
    {
        $app->instance(Google2FA::class, $this);

        $contract = TwoFactorAuthenticationProvider::class;

        if (! array_key_exists($contract, $app->getBindings())) {
            throw new LogicException(
                "{$contract} must be registered with bind() or singleton() and receive Google2FA from the container,"
                .' so that a test can swap in the fixed-clock engine.'
            );
        }

        $app->forgetInstance($contract);

        return $this;
    }
}
