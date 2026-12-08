<?php

namespace App\Providers;

use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Listeners\LogAuthenticationEvents;
use App\Models\User;
use App\Support\SecurityLog;
use App\Support\TotpReplayGuardProvider;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // ADR-30: the TOTP replay guard replaces Fortify's 2FA provider (2.8, 10.3). Package
        // providers register before this one, so this binding wins over Fortify's singleton. It is
        // a singleton (never instance()) and takes Google2FA from the container, so the tests'
        // fixed-clock engine can replace the clock (design TS8 5a).
        $this->app->singleton(
            TwoFactorAuthenticationProvider::class,
            static fn (Application $app): TotpReplayGuardProvider => new TotpReplayGuardProvider(
                $app->make(Google2FA::class),
                $app->make(CacheFactory::class)->store('database'),
                (string) $app->make('config')->get('app.key'),
            ),
        );

        // NFR-11: a refused code on the 2FA setup-confirmation form is logged. Fortify's
        // ConfirmedTwoFactorAuthenticationController gets the action by method injection, so this
        // binding replaces it. bind(), not singleton(): the action keeps the provider it was built
        // with, and the provider singleton is rebuilt when the tests swap the TOTP engine.
        $this->app->bind(FortifyConfirmTwoFactorAuthentication::class, ConfirmTwoFactorAuthentication::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Outside production, lazy loading, silently discarded (non-fillable) attributes and
        // reads of missing attributes throw, so tests and development catch them.
        Model::shouldBeStrict(! $this->app->isProduction());

        // 1.3: the password policy's length rule, used by PasswordValidationRules (ADR-34).
        Password::defaults(static fn (): Password => Password::min(12));

        // A signed-in user who opens a guest-only page (sign-in, registration, 2FA challenge) goes
        // straight to Fortify's home, /miners, instead of through "/" (design "API contracts").
        RedirectIfAuthenticated::redirectUsing(static fn (): string => Fortify::redirects('login'));

        // NFR-11: failed sign-ins and second factors, recovery code use and 2FA settings changes.
        // Registered here, explicitly. The listener has no handle*() or __invoke() method, so
        // event discovery (on by default for app/Listeners) does not register it a second time.
        Event::subscribe(LogAuthenticationEvents::class);

        $this->configureRateLimiting();
    }

    /**
     * The named rate limiters (tech.md: all of them are defined here).
     *
     * routes/web.php applies `login` to POST /login, `two-factor` to POST /two-factor-challenge
     * (the names in config/fortify.php "limiters") and `password-confirm` to POST
     * /user/confirm-password as route middleware, so a refused request gets its 429 before the
     * controller runs and the password or code is never checked (1.7, 2.10, 10.4, 10.5, 10.11).
     * routes/web.php applies `pool-change` (4.8) and `profile-picture` (10.6) to their routes.
     *
     * Named limits are keyed md5(limiter name . key), so each stacked limit has its own key prefix
     * and the counters never merge. Every limit of a limiter is checked before any is counted, so a
     * refused request does not use up another limit.
     *
     * Fortify's Lockout event does not fire with route throttling, so each refusal is written to
     * the security log here (NFR-11, and NFR-5 for pool changes), with the user ID only when the
     * account exists.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request): array {
            $submitted = $request->input(Fortify::username());
            $email = is_string($submitted) ? Str::lower($submitted) : '';
            $ip = (string) $request->ip();

            $lockout = fn (Request $request, array $headers): Response => $this->lockoutResponse(
                $request,
                $headers,
                SecurityLog::LOGIN_LOCKED_OUT,
                $this->accountIdForEmail($email),
            );

            return [
                // 1.7: 5 per minute for one email address and client IP pair.
                Limit::perMinute(5)->by('login:'.$email.'|'.$ip)->response($lockout),
                // 10.5: 20 per minute from one client IP, whatever the email addresses.
                Limit::perMinute(20)->by('login-ip:'.$ip)->response($lockout),
            ];
        });

        RateLimiter::for('two-factor', function (Request $request): array {
            // The pending sign-in: Fortify puts the user's ID in the session after a correct
            // password for an account with 2FA.
            $pending = $request->hasSession() ? $request->session()->get('login.id') : null;
            $pendingUserId = is_int($pending) || (is_string($pending) && ctype_digit($pending)) ? (int) $pending : null;

            // Without a pending sign-in (no session, or no correct password yet), the requests are
            // counted per client IP, so they do not all share one bucket.
            $subject = $pendingUserId !== null ? (string) $pendingUserId : 'ip:'.$request->ip();

            $lockout = fn (Request $request, array $headers): Response => $this->lockoutResponse(
                $request,
                $headers,
                SecurityLog::TWO_FACTOR_LOCKED_OUT,
                $pendingUserId,
            );

            return [
                // 2.10: 5 per minute for one pending sign-in.
                Limit::perMinute(5)->by('2fa-min:'.$subject)->response($lockout),
                // 10.4: 20 FAILED challenges per hour for one account. after() counts a request only
                // once it has run and nobody got signed in (a wrong code or recovery code, a
                // malformed field, no pending sign-in), so successful sign-ins never use up the
                // hour. It is still checked before the controller: the 21st gets 429 unchecked.
                Limit::perHour(20)->by('2fa-hour:'.$subject)
                    ->after(static fn (Response $response): bool => $request->user() === null)
                    ->response($lockout),
            ];
        });

        // 4.8, NFR-5, TH19: 5 pool change requests per minute per signed-in user, applied as
        // throttle:pool-change on miners.pool-url.update. Middleware priority runs auth, then
        // throttle, then route-model binding, then can, then validation (TS8 7), and the request
        // is counted before it goes on, so every request of a signed-in user counts, whatever its
        // outcome (404, validation error, unchanged URL). Guests and requests with a bad CSRF token
        // are refused before this runs and are not counted. Keyed by user ID only, never by IP.
        RateLimiter::for('pool-change', function (Request $request): Limit {
            $id = $request->user()?->getAuthIdentifier();
            $userId = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;

            // Without a user (the route is behind auth, so never in practice) the client IP is
            // the key, under its own prefix, so the requests are still limited.
            $key = $userId !== null ? 'pool-change:'.$userId : 'pool-change-ip:'.$request->ip();

            return Limit::perMinute(5)->by($key)->response(
                fn (Request $request, array $headers): Response => $this->lockoutResponse(
                    $request,
                    $headers,
                    SecurityLog::POOL_CHANGE_RATE_LIMITED,
                    $userId,
                ),
            );
        });

        // 10.6, TH06: 10 profile picture uploads per minute per signed-in user, applied as
        // throttle:profile-picture on profile-pictures.store. The throttle middleware runs before
        // the controller, so a refused upload is never validated, decoded or stored: decoding costs
        // CPU, and this caps it. A refusal is logged as upload.rejected (too_many_attempts), then
        // the standard 429 response (Retry-After, X-RateLimit-*).
        RateLimiter::for('profile-picture', function (Request $request): Limit {
            $id = $request->user()?->getAuthIdentifier();
            $userId = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;

            // Without a user (the route is behind auth, so never in practice) the client IP is
            // the key, under its own prefix.
            $key = $userId !== null ? 'profile-picture:'.$userId : 'profile-picture-ip:'.$request->ip();

            return Limit::perMinute(10)->by($key)->response(
                fn (Request $request, array $headers): Response => $this->lockoutResponse(
                    $request,
                    $headers,
                    SecurityLog::UPLOAD_REJECTED,
                    $userId,
                ),
            );
        });

        // 10.11, ADR-37: 5 password confirmations per minute per signed-in user, applied as
        // throttle:password-confirm on password.confirm.store. auth runs first, so guests are sent
        // to /login uncounted; every attempt of a signed-in user counts, right or wrong, and the 6th
        // in a minute gets 429 before the controller runs, so the password is not checked. Keyed by
        // user ID only, never by IP, so a session cannot spread its guesses over addresses.
        RateLimiter::for('password-confirm', function (Request $request): Limit {
            $id = $request->user()?->getAuthIdentifier();
            $userId = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;

            // Without a user (the route is behind auth, so never in practice) the client IP is
            // the key, under its own prefix.
            $key = $userId !== null ? 'password-confirm:'.$userId : 'password-confirm-ip:'.$request->ip();

            return Limit::perMinute(5)->by($key)->response(
                fn (Request $request, array $headers): Response => $this->lockoutResponse(
                    $request,
                    $headers,
                    SecurityLog::PASSWORD_CONFIRM_LOCKED_OUT,
                    $userId,
                ),
            );
        });
    }

    /**
     * Log a sign-in, 2FA, pool change, upload or password confirmation lockout, then answer with the
     * standard 429 page (or JSON) and the Retry-After and X-RateLimit-* headers the limiter
     * computed. The 429 page words the pool change limit on its own
     * (resources/views/errors/429.blade.php).
     *
     * @param  array<string, int|string>  $headers
     */
    private function lockoutResponse(Request $request, array $headers, string $event, ?int $userId): Response
    {
        SecurityLog::record($event, 'too_many_attempts', userId: $userId, request: $request);

        return $this->app->make(ExceptionHandler::class)->render(
            $request,
            new ThrottleRequestsException('Too Many Attempts.', null, $headers),
        );
    }

    /**
     * The ID of the account with this (already lower-cased) email address, or null when there is
     * none. Only the ID is ever logged: never the submitted email (NFR-11).
     */
    private function accountIdForEmail(string $email): ?int
    {
        if ($email === '') {
            return null;
        }

        $id = User::query()->where('email', $email)->value('id');

        return $id === null ? null : (int) $id;
    }
}
