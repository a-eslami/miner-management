<?php

use App\Http\Controllers\MinerController;
use App\Http\Controllers\MinerPoolUrlController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfilePictureController;
use App\Http\Controllers\TwoFactorSettingsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;
use Laravel\Fortify\Http\Controllers\ConfirmedTwoFactorAuthenticationController;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticationController;

// Fortify's sign-in, registration, sign-out, password confirmation and 2FA routes are declared
// at the end of this file. The /up health check is in bootstrap/app.php, outside the web group.

Route::get('/', fn (Request $request) => redirect()->route($request->user() !== null ? 'miners.index' : 'login'))
    ->name('home');

Route::middleware('auth')->group(function () {
    // Requirement 3: the signed-in user's miners. /miners is Fortify's home path.
    Route::get('/miners', [MinerController::class, 'index'])->name('miners.index');
    // Before /miners/{miner}, so "create" is never taken for a miner ID.
    Route::get('/miners/create', [MinerController::class, 'create'])->name('miners.create');
    Route::post('/miners', [MinerController::class, 'store'])->name('miners.store');
    // 4.2, ADR-12: plain route-model binding, then MinerPolicy. A missing miner and another
    // user's miner give the same 404; only the second is logged (NFR-5).
    Route::get('/miners/{miner}', [MinerController::class, 'show'])
        ->middleware('can:view,miner')
        ->name('miners.show');
    // 4.1, 4.3-4.8, Requirement 6: change the pool URL. Middleware priority runs auth, throttle,
    // bindings, then can (TS8 7): a guest goes to /login uncounted, and every request of a
    // signed-in user is counted before the miner is looked up, authorised or validated (4.8).
    // Another user's miner gets the same 404 as a missing one (ADR-12).
    Route::patch('/miners/{miner}/pool-url', MinerPoolUrlController::class)
        ->middleware(['throttle:pool-change', 'can:update,miner'])
        ->name('miners.pool-url.update');

    // 7.1: the profile page: current picture, upload form, link to the 2FA settings.
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    // 7.1-7.6, 7.10-7.12, 10.6: upload a picture. throttle runs before the controller, so the 11th
    // upload in a minute gets 429 before anything is validated, decoded or stored.
    Route::post('/profile-pictures', [ProfilePictureController::class, 'store'])
        ->middleware('throttle:profile-picture')
        ->name('profile-pictures.store');
    // 7.8, 7.9, 10.7: read a picture back, only through this route and only your own. Another
    // user's picture gets the same 404 as a missing one (UserPolicy, uniform 404 renderer).
    Route::get('/profile-pictures/{user}', [ProfilePictureController::class, 'show'])
        ->middleware('can:viewProfilePicture,user')
        ->name('profile-pictures.show');

    // 2.1-2.4, 2.11: the page needs a password confirmed in the last 15 minutes
    // (auth.password_timeout), like Fortify's 2FA routes its forms post to.
    Route::get('/settings/two-factor', [TwoFactorSettingsController::class, 'show'])
        ->middleware('password.confirm')
        ->name('settings.two-factor');
});

/*
 * Fortify's routes: sign-in, sign-out, registration, password confirmation and 2FA (Requirements
 * 1 and 2). FortifyServiceProvider calls Fortify::ignoreRoutes(), so Fortify registers none of its
 * own; these are the ones the app's pages use, as Fortify 1.44 declares them in
 * vendor/laravel/fortify/routes/routes.php: same URIs, names, controllers and middleware, with
 * Fortify's guard "web" and the limiters named in config/fortify.php "limiters". Compare with that
 * file when Fortify is upgraded.
 *
 * Left out (2.13, 10.8, ADR-37): GET user/two-factor-qr-code and GET user/two-factor-secret-key,
 * which returned the TOTP secret also after 2FA was on, GET user/two-factor-recovery-codes and
 * GET user/confirmed-password-status. The UI never called them.
 *
 * One change from Fortify: throttle:password-confirm on password.confirm.store (10.11).
 */
Route::get('/login', [AuthenticatedSessionController::class, 'create'])
    ->middleware(['guest:web'])
    ->name('login');
Route::post('/login', [AuthenticatedSessionController::class, 'store'])
    ->middleware(['guest:web', 'throttle:login'])
    ->name('login.store');
Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware(['auth:web'])
    ->name('logout');

Route::get('/register', [RegisteredUserController::class, 'create'])
    ->middleware(['guest:web'])
    ->name('register');
Route::post('/register', [RegisteredUserController::class, 'store'])
    ->middleware(['guest:web'])
    ->name('register.store');

// 2.11: the page that sets the password confirmation the 2FA routes need. 10.11: 5 attempts per
// minute per account; throttle runs after auth and before the controller, so a refused attempt
// is never checked. A wrong password is logged by App\Actions\Fortify\ConfirmPassword.
Route::get('/user/confirm-password', [ConfirmablePasswordController::class, 'show'])
    ->middleware(['auth:web'])
    ->name('password.confirm');
Route::post('/user/confirm-password', [ConfirmablePasswordController::class, 'store'])
    ->middleware(['auth:web', 'throttle:password-confirm'])
    ->name('password.confirm.store');

Route::get('/two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'create'])
    ->middleware(['guest:web'])
    ->name('two-factor.login');
Route::post('/two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'store'])
    ->middleware(['guest:web', 'throttle:two-factor'])
    ->name('two-factor.login.store');

// The forms of the 2FA settings page post here. 2.11: each needs a password confirmed in the last
// 15 minutes (Fortify adds password.confirm because of 'confirmPassword' => true in config).
Route::middleware(['auth:web', 'password.confirm'])->group(function () {
    Route::post('/user/two-factor-authentication', [TwoFactorAuthenticationController::class, 'store'])
        ->name('two-factor.enable');
    Route::post('/user/confirmed-two-factor-authentication', [ConfirmedTwoFactorAuthenticationController::class, 'store'])
        ->name('two-factor.confirm');
    Route::delete('/user/two-factor-authentication', [TwoFactorAuthenticationController::class, 'destroy'])
        ->name('two-factor.disable');
    Route::post('/user/two-factor-recovery-codes', [RecoveryCodeController::class, 'store'])
        ->name('two-factor.regenerate-recovery-codes');
});
