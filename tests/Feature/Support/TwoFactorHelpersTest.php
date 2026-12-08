<?php

namespace Tests\Feature\Support;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use PHPUnit\Framework\Attributes\Group;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FixedClockGoogle2FA;
use Tests\Support\Totp;
use Tests\Support\TwoFactorHelpers;
use Tests\TestCase;

/**
 * Self-checks for Tests\Support\TwoFactorHelpers (task 11a). The helpers the task 6 smoke tests
 * already use through InteractsWithTwoFactor are covered there; these check the rest.
 */
#[Group('support')]
final class TwoFactorHelpersTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorHelpers;

    private const PASSWORD = 'amber-lattice-41-meadow';

    private const IP = '203.0.113.30';

    public function test_ts3_fixed_two_factor_clock_freezes_carbon_and_binds_the_engine_at_the_same_instant(): void
    {
        $engine = $this->useFixedTwoFactorClock('2026-12-07 12:34:56 UTC');

        $this->assertSame('2026-12-07 12:34:56', now()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(FixedClockGoogle2FA::stepAt('2026-12-07 12:34:56 UTC'), $engine->step());
        $this->assertSame($engine, $this->app->make(Google2FA::class));

        $this->travel(1)->hours();
        $this->assertSame(FixedClockGoogle2FA::stepAt('2026-12-07 12:34:56 UTC'), $engine->step(), 'travel() moves Carbon only.');
    }

    public function test_ts3_enable_two_factor_for_runs_fortifys_action_confirmed_or_pending(): void
    {
        $this->useFixedTwoFactorClock();
        $events = [];
        Event::listen([TwoFactorAuthenticationEnabled::class, TwoFactorAuthenticationConfirmed::class], function (object $event) use (&$events): void {
            $events[] = $event::class;
        });

        $confirmed = $this->enableTwoFactorFor(User::factory()->create()->fresh());
        $pending = $this->enableTwoFactorFor(User::factory()->create()->fresh(), confirmed: false);

        $this->assertTrue($confirmed->hasEnabledTwoFactorAuthentication());
        $this->assertTrue(now()->equalTo($confirmed->two_factor_confirmed_at));
        $this->assertCount(8, $confirmed->recoveryCodes());
        $this->assertSame(32, strlen(Totp::secret($confirmed)), "The secret comes from the app's provider (secret-length 32).");

        $this->assertNotNull($pending->two_factor_secret, 'Setup started.');
        $this->assertNull($pending->two_factor_confirmed_at);
        $this->assertFalse($pending->hasEnabledTwoFactorAuthentication());

        $this->assertSame([TwoFactorAuthenticationEnabled::class, TwoFactorAuthenticationEnabled::class], $events, 'Only the Enabled event fires.');
    }

    /**
     * The pending sign-in, by the password step or seeded as Fortify stores it, lets a valid code
     * sign in; a browser without one is refused.
     */
    public function test_ts3_pending_login_by_password_or_seeded_lets_a_valid_code_sign_in(): void
    {
        $engine = $this->useFixedTwoFactorClock();
        $user = $this->enableTwoFactorFor(User::factory()->create(['password' => self::PASSWORD])->fresh());

        $this->startTwoFactorLogin($user, self::PASSWORD, self::IP);
        $this->assertSame($user->id, session('login.id'));
        $this->assertSame(self::IP, $this->app['request']->ip());
        $this->postTwoFactorChallenge(['code' => Totp::code($user)])->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);

        // A new TOTP step, so the replay guard does not refuse the next valid code.
        $engine->advance();
        $code = Totp::code($user);

        // Control: a browser with no pending sign-in is refused, even with a valid code.
        $this->freshBrowser();
        $this->postTwoFactorChallenge(['code' => $code], self::IP)
            ->assertRedirect('/two-factor-challenge')
            ->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->freshBrowser();
        $this->withPendingTwoFactorLogin($user)->postTwoFactorChallenge(['code' => $code], self::IP)
            ->assertRedirect('/miners');
        $this->assertAuthenticatedAs($user);
    }
}
