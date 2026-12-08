<?php

namespace App\Providers;

use App\Actions\Fortify\ConfirmPassword;
use App\Actions\Fortify\CreateNewUser;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Actions\ConfirmPassword as FortifyConfirmPassword;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * 2.13, 10.8, ADR-37: Fortify's own route file is not loaded. It would also register four
     * JSON routes the UI never calls, two of which hand out the live TOTP secret once 2FA is on:
     * two-factor.qr-code, two-factor.secret-key, two-factor.recovery-codes and
     * password.confirmation. The end of routes/web.php declares the Fortify routes the app does
     * use, with Fortify's controllers and middleware. This must run in register(): Fortify's
     * provider loads its routes in its boot(), which runs before any app provider boots.
     */
    public function register(): void
    {
        Fortify::ignoreRoutes();

        // 10.11, NFR-11: a wrong password at the password confirmation is logged. Fortify's
        // ConfirmablePasswordController resolves the action with app(), so this binding replaces it.
        $this->app->bind(FortifyConfirmPassword::class, ConfirmPassword::class);
    }

    /**
     * Bootstrap any application services.
     *
     * The `login` and `two-factor` rate limiters that Fortify's routes use (config/fortify.php
     * "limiters") are defined in AppServiceProvider, with every other limiter.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        // Our own Blade views for Fortify's GET routes (ADR-2). The 2FA settings page is the app's
        // own route, settings.two-factor (TwoFactorSettingsController).
        Fortify::loginView(fn () => view('auth.login'));
        Fortify::registerView(fn () => view('auth.register'));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
    }
}
