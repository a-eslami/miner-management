<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FixedClockGoogle2FA;

/**
 * Self-checks for the fixed-clock TOTP engine (design.md TS3), and the google2fa behaviour the
 * replay guard of ADR-30 builds on (TS8).
 */
#[Group('support')]
final class FixedClockGoogle2FATest extends TestCase
{
    /** RFC 6238 style test secret (base32 "Hello!\xDE\xAD\xBE\xEF"); fixed, so codes are deterministic. */
    private const SECRET = 'JBSWY3DPEHPK3PXP';

    public function test_ts3_default_clock_is_2026_12_07_10_00_utc(): void
    {
        $engine = new FixedClockGoogle2FA;

        $this->assertSame(intdiv(gmmktime(10, 0, 0, 12, 7, 2026), 30), $engine->step());
        $this->assertSame($engine->step(), $engine->getTimestamp());
        $this->assertSame($engine->step(), FixedClockGoogle2FA::stepAt('2026-12-07T10:00:29Z'));
        $this->assertSame($engine->step() + 1, FixedClockGoogle2FA::stepAt('2026-12-07 10:00:30 UTC'));
    }

    public function test_ts3_codes_come_from_the_set_step_not_the_wall_clock(): void
    {
        $engine = new FixedClockGoogle2FA(1_000_000);

        $this->assertSame($engine->oathTotp(self::SECRET, 1_000_000), $engine->getCurrentOtp(self::SECRET));

        $engine->advance(3);
        $this->assertSame(1_000_003, $engine->step());
        $this->assertSame($engine->oathTotp(self::SECRET, 1_000_003), $engine->getCurrentOtp(self::SECRET));

        $engine->setStep(7)->advance(-2);
        $this->assertSame(5, $engine->getTimestamp());

        $engine->travelTo('2026-12-07 10:01:00 UTC');
        $this->assertSame(FixedClockGoogle2FA::stepAt('2026-12-07 10:00:00 UTC') + 2, $engine->step());
        $this->assertSame($engine->step(), FixedClockGoogle2FA::at('2026-12-07 10:01:00 UTC')->step());
    }

    /** TS8 "the TOTP window": google2fa's default window is 1 step either side. */
    public function test_ts8_default_window_accepts_one_step_either_side(): void
    {
        $engine = new FixedClockGoogle2FA(500);
        $code = $engine->getCurrentOtp(self::SECRET);

        $this->assertSame(1, (new Google2FA)->getWindow());
        $this->assertSame(1, $engine->getWindow());
        $this->assertTrue($engine->verifyKey(self::SECRET, $code));
        $this->assertTrue($engine->setStep(501)->verifyKey(self::SECRET, $code));
        $this->assertTrue($engine->setStep(499)->verifyKey(self::SECRET, $code));
        $this->assertFalse($engine->setStep(502)->verifyKey(self::SECRET, $code));
        $this->assertFalse($engine->setStep(498)->verifyKey(self::SECRET, $code));
    }

    /**
     * TS8 / ADR-30: verifyKeyNewer() returns true (not the step) when no previous step is given,
     * returns the matched step when one is, and refuses the given step and any earlier one.
     */
    public function test_ts8_verify_key_newer_reports_the_matched_step_only_with_a_previous_step(): void
    {
        $engine = new FixedClockGoogle2FA(500);
        $previousStepCode = $engine->oathTotp(self::SECRET, 499);

        $this->assertTrue($engine->verifyKeyNewer(self::SECRET, $previousStepCode, null));
        $this->assertSame(499, $engine->verifyKeyNewer(self::SECRET, $previousStepCode, 0));
        $this->assertSame(499, $engine->verifyKeyNewer(self::SECRET, $previousStepCode, 498));
        $this->assertFalse($engine->verifyKeyNewer(self::SECRET, $previousStepCode, 499));
        $this->assertFalse($engine->verifyKeyNewer(self::SECRET, $previousStepCode, 500));
    }
}
