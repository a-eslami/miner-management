<?php

namespace Tests\Feature\Security;

use Illuminate\Routing\Route;
use Laravel\Fortify\Features;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Requirement 10.8: no account route beyond those Requirements 1, 2 and 7 need (task 11c; design
 * traceability row 10.8). The whole route table is also pinned, so any new route fails here until
 * it has been reviewed and added to REVIEWED_ROUTES.
 */
final class RouteInventoryTest extends TestCase
{
    /**
     * Every route of the application, reviewed in task 11c against `php artisan route:list`:
     * method(s), URI, name. HEAD is left out (it comes with GET). Task F1 (2.13, ADR-37) removed
     * Fortify's JSON routes two-factor.qr-code, two-factor.secret-key, two-factor.recovery-codes
     * (GET) and password.confirmation: routes/web.php declares only the Fortify routes the app uses.
     */
    private const REVIEWED_ROUTES = [
        ['GET', '/', 'home'],
        ['GET', 'login', 'login'],
        ['POST', 'login', 'login.store'],
        ['POST', 'logout', 'logout'],
        ['GET', 'miners', 'miners.index'],
        ['POST', 'miners', 'miners.store'],
        ['GET', 'miners/create', 'miners.create'],
        ['GET', 'miners/{miner}', 'miners.show'],
        ['PATCH', 'miners/{miner}/pool-url', 'miners.pool-url.update'],
        ['GET', 'profile', 'profile.show'],
        ['POST', 'profile-pictures', 'profile-pictures.store'],
        ['GET', 'profile-pictures/{user}', 'profile-pictures.show'],
        ['GET', 'register', 'register'],
        ['POST', 'register', 'register.store'],
        ['GET', 'settings/two-factor', 'settings.two-factor'],
        ['GET', 'two-factor-challenge', 'two-factor.login'],
        ['POST', 'two-factor-challenge', 'two-factor.login.store'],
        ['GET', 'up', 'health'],
        ['GET', 'user/confirm-password', 'password.confirm'],
        ['POST', 'user/confirm-password', 'password.confirm.store'],
        ['POST', 'user/confirmed-two-factor-authentication', 'two-factor.confirm'],
        ['POST', 'user/two-factor-authentication', 'two-factor.enable'],
        ['DELETE', 'user/two-factor-authentication', 'two-factor.disable'],
        ['POST', 'user/two-factor-recovery-codes', 'two-factor.regenerate-recovery-codes'],
    ];

    /** Route names Fortify (or a starter kit) uses for the account features 10.8 rules out. */
    private const FORBIDDEN_NAMES = [
        'password.request', 'password.reset', 'password.email', 'password.update',
        'verification.notice', 'verification.verify', 'verification.send',
        'user-profile-information.update', 'user-password.update',
        'profile.edit', 'profile.update', 'profile.destroy', 'user.destroy', 'account.destroy',
    ];

    /** URI fragments of the same features, whatever the route is named. */
    private const FORBIDDEN_URI_PATTERNS = [
        'password reset' => '#(forgot|reset)-password#i',
        'email verification' => '#(email/verif|verify-email|verification)#i',
        'profile or email change' => '#user/profile-information|profile/(edit|update|email)#i',
        'password change' => '#user/password|password/(update|change)|change-password#i',
        'passkey' => '#passkey|webauthn#i',
        'account deletion' => '#(delete|destroy|deletion)#i',
    ];

    #[Group('req-10.8')]
    public function test_10_8_no_unspecified_account_routes(): void
    {
        $routes = RouteInventory::routes();
        $found = [];

        foreach ($routes as $route) {
            /** @var Route $route */
            $name = (string) $route->getName();
            $description = RouteInventory::describe($route);

            if (in_array($name, self::FORBIDDEN_NAMES, true) || str_contains(strtolower($name), 'passkey')) {
                $found[] = $description.': forbidden name';
            }

            foreach (self::FORBIDDEN_URI_PATTERNS as $feature => $pattern) {
                if (preg_match($pattern, $route->uri()) === 1) {
                    $found[] = "{$description}: {$feature}";
                }
            }

            // Account deletion: the only DELETE route turns 2FA off; nothing deletes the user.
            if (in_array('DELETE', $route->methods(), true) && $name !== 'two-factor.disable') {
                $found[] = $description.': DELETE route';
            }

            // Profile changes: the only profile write is the picture upload (Requirement 7).
            if (array_intersect(['PUT', 'PATCH'], $route->methods()) !== [] && ! str_starts_with($route->uri(), 'miners/')) {
                $found[] = $description.': update route outside the miners';
            }
        }

        $this->assertSame([], $found);

        // The patterns themselves match the routes Fortify would add (positive control) and leave
        // the password confirmation routes alone.
        foreach (['forgot-password', 'reset-password/{token}', 'email/verify', 'email/verification-notification', 'user/profile-information', 'user/password', 'user/passkeys', 'user/delete'] as $uri) {
            $this->assertTrue($this->matchesAny($uri), "{$uri} is caught by a pattern.");
        }
        foreach (['user/confirm-password', 'user/two-factor-recovery-codes', 'user/two-factor-authentication'] as $uri) {
            $this->assertFalse($this->matchesAny($uri), "{$uri} is allowed.");
        }

        // The Fortify features behind those routes are off; only registration and TOTP 2FA are on.
        $this->assertTrue(Features::enabled(Features::registration()));
        $this->assertTrue(Features::enabled(Features::twoFactorAuthentication()));
        foreach (['resetPasswords', 'emailVerification', 'updateProfileInformation', 'updatePasswords', 'passkeys'] as $feature) {
            $this->assertFalse(Features::enabled(Features::$feature()), "Fortify feature {$feature} is off.");
        }
    }

    #[Group('req-10.8')]
    public function test_route_table_matches_reviewed_inventory(): void
    {
        $actual = RouteInventory::routes()
            ->map(static fn (Route $route): array => [
                implode('|', array_values(array_diff($route->methods(), ['HEAD']))),
                $route->uri(),
                (string) $route->getName(),
            ])
            ->sortBy(static fn (array $row): string => $row[1].' '.$row[0])
            ->values()
            ->all();

        $expected = collect(self::REVIEWED_ROUTES)->sortBy(static fn (array $row): string => $row[1].' '.$row[0])->values()->all();

        $this->assertSame($expected, $actual, 'A route was added, removed or changed: review it for 10.8 and update REVIEWED_ROUTES.');
    }

    private function matchesAny(string $uri): bool
    {
        foreach (self::FORBIDDEN_URI_PATTERNS as $pattern) {
            if (preg_match($pattern, $uri) === 1) {
                return true;
            }
        }

        return false;
    }
}
