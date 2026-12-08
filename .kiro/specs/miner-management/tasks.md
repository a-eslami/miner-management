# Tasks: Miner management (Part 1 build)

Source: [requirements.md](./requirements.md) (re-approved 2026-12-07; 80 criteria plus NFR-1 to NFR-12) and [design.md](./design.md) (approved 2026-12-08).

Rules for every task:
- **One writing agent at a time.**
- **Task size (user, 2026-12-08):** tasks are small: one area and a handful of files. Larger tasks were split into lettered sub-tasks.
- **Running-stack checks (user, 2026-12-08):** no task brings up the Docker stack (`docker compose up`) or a throwaway compose project for live checks. All such checks are collected in task 22; the UI review in task 26 uses the stack that task 22 starts. Tests still run inside the `test` container (`docker compose run --rm --build test`), since the host has no PHP.
- **Files** is the allow-list for the task.
- **Test commands:** run tests with `docker compose run --rm --build test`, and once task 2 is done, Pint with `docker compose run --rm test vendor/bin/pint --test`. Every code task's done-when includes a passing suite and a clean Pint run.
- **Failing tests:** a test that fails because of a code defect is never weakened or skipped. The test agent keeps it, reports it, and the lead creates a fix task for the code's owner.
- **Never run:**
  - `git` write commands
  - `key:generate`, `config:cache` or `storage:link`
  - any install that the task's _Approval_ line does not cover

## Group 1: Foundation

- [x] 1. Scaffold Laravel 13 and Fortify without host PHP
  - **Create the skeleton:** use the official `composer:2` image (or `php:8.4-cli` if `artisan` needs an extension the composer image lacks). For example, run `create-project laravel/laravel` into a temporary folder inside the container, then copy it into the project root next to `.kiro/`.
    - Use `--no-scripts`. Do not run `key:generate`.
    - Delete any `.env` that the scaffold writes.
    - Generate `package-lock.json` inside the Node 24 image, not on Windows (design, Deployment risk 6).
  - **Install and clean up Fortify** (ADR-17, ADR-29):
    - Run `composer require laravel/fortify:^1.44`, then `php artisan fortify:install`.
    - Enable only `Features::registration()` and `Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true])`.
    - Delete the ResetUserPassword, UpdateUserPassword and UpdateUserProfileInformation stubs and the published passkeys migration.
    - Remove `laravel/sail`.
    - Set `home` to `/miners`, `lowercase_usernames` to true and `auth.password_timeout` to 900.
    - Make `argon2id` the default hashing driver (ADR-34).
  - Report the installed versions of Laravel, Fortify, PHPUnit, Vite and Tailwind.
  - _Requirements: 10.8, 2.11, NFR-1, NFR-9, NFR-12_
  - _Owner: backend_
  - _Files: project root skeleton: `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `artisan`, `phpunit.xml`, `vite.config.js`, `.env.example`, `.gitignore`, `.editorconfig`, `app/**`, `bootstrap/**`, `config/**`, `database/**`, `public/**`, `resources/**`, `routes/**`, `storage/**` (skeleton dirs), `tests/**` (skeleton examples only). Never `.kiro/`._
  - _Depends: —_
  - _Approval: pulling `composer:2` and `php:8.4-cli` (approved 2026-12-07); installing Composer and npm packages (approved 2026-12-07); pulling the Node 24 image (approved 2026-12-08)._
  - _Done when:_
    - `php artisan --version` inside the PHP image prints `Laravel Framework 13.`
    - `php artisan route:list` shows the Fortify login, register, logout, two-factor and password-confirm routes, and none of these: `password.request`, `password.reset`, `password.email`, `password.update`, `verification.*`, `user-profile-information.update`, `user-password.update`, passkeys.
    - `composer.lock` pins `laravel/framework` 13.x and `laravel/fortify` ≥ 1.44.
    - No `.env` file exists.

- [x] 2. Container setup
  - _Note (2026-12-08): every check passed on `APP_PORT=8001`. Port 8000 on this machine is held by an unrelated local process. Task 22 re-runs the checks on 8000._
  - **Build files:** implement design.md "Deployment and operations": a multi-stage `Dockerfile` (php-base, vendor, assets, app, test, web) with base images pinned by index digest, `docker-compose.yml`, `docker-compose.dev.yml`, `docker/nginx/default.conf`, `docker/php/{app.ini,dev.ini,fpm-pool.conf}` and `docker/entrypoint.sh`.
  - **Repository files:** `.dockerignore`. The test image must keep README.md, .gitignore, .gitattributes, .env.example and docker/ (ADR-33). Also `.gitattributes` and the `.gitignore` additions.
  - **`.env.example`:** `APP_DEBUG=false`, `CACHE_STORE=database`, `SESSION_DRIVER=file`, `HASH_DRIVER=argon2id`, `APP_KEY=` (empty).
  - **`config/app.php`:** only the `APP_KEY_FILE` key line (ADR-22).
  - **From task 1:** copy `.npmrc` (`ignore-scripts=true`) into the assets stage before `npm ci`. Use PHP 8.4.28 or later, because composer.json pins `platform.php` to 8.4.28.
  - **Build-time assertions:** GD supports JPEG, PNG and WebP; `PASSWORD_ARGON2ID` is defined; `composer check-platform-reqs` passes.
  - _Requirements: 6.5, 7.7, 8.5, 10.1, NFR-3, NFR-8, NFR-12_
  - _Owner: devops_
  - _Files: `Dockerfile`, `docker-compose.yml`, `docker-compose.dev.yml`, `docker/**`, `.dockerignore`, `.gitattributes`, `.gitignore`, `.env.example`, `config/app.php` (key line only)_
  - _Depends: 1_
  - _Approval: pulling the Node 24 and `nginx/nginx-unprivileged:1.30-alpine` images (approved 2026-12-08); local `docker compose` build/up/run/config/down -v (local volume only)._
  - _Done when:_
    - `docker compose up --build --wait` exits 0.
    - Against http://localhost:8000: `/up` returns 200, and `/x.php`, `/index.php`, `/storage/x` and `/.env` each return 404.
    - `docker compose run --rm --build test` passes the skeleton tests.
    - `docker compose config` shows the port bound to `127.0.0.1`, no `APP_KEY`, `SESSION_DRIVER: file` and `CACHE_STORE: database`.
    - The key file's hash is the same before and after a second `docker compose up`.

- [x] 3. Test infrastructure
  - **`phpunit.xml`:** set `force="true"` on the env values listed in design TS0 and Deployment "Test isolation", including low-cost Argon values.
  - **Test plumbing:** a `tests/bootstrap.php` key fallback, and `tests/TestCase.php` with the in-memory DB guard, `withoutVite()`, `Http::preventStrayRequests()` and `Process::preventStrayProcesses()`.
  - **Helpers in `tests/Support/`:** ImageFixtures, ImageInspector, Totp, FixedClockGoogle2FA, LogCapture, RouteInventory, PoolUrlCases, with self-tests.
  - **Meta tests:** PlatformTest (GD formats, ini values, argon2id) and TestEnvironmentTest.
  - **From task 2:** the code tree is read-only in the test image, so set phpunit.xml `cacheResult="false"` (or a writable `cacheDirectory`).
  - **From task 1:** replace `BCRYPT_ROUNDS` with low-cost Argon values. Investigate the `php artisan test` warning `file_get_contents(/app/.env): Failed to open stream`.
  - **Scaffold check:** confirm every item in design TS8 ("Confirm on scaffold") against `vendor/` and report each one.
  - _Requirements: 8.5, NFR-8_
  - _Owner: test_
  - _Files: `phpunit.xml`, `tests/bootstrap.php`, `tests/TestCase.php`, `tests/Support/**`, `tests/Unit/Support/**`, `tests/Feature/Meta/PlatformTest.php`, `tests/Feature/Meta/TestEnvironmentTest.php`_
  - _Depends: 2_
  - _Done when:_
    - `docker compose run --rm --build test` passes.
    - The report answers every TS8 item with file:line evidence from `vendor/`.

## Group 2: Backend features
Each task includes the backend's own tests. The traceability tests come in group 3.

- [x] 4. HTTP pipeline and security baseline
  - _Note (2026-12-08):_
    - 174 tests pass.
    - phpunit.xml has the forced `<env>` line for `LOG_SECURITY_STREAM`, but not the matching `<server>` line: TestEnvironmentTest pins the exact `<server>` list, so that line moves to task 11.
    - `/up` is the app's own plain-text route named `health`, outside the web group.
    - SecurityLog API: `SecurityLog::record(event, reason, userId, minerId, request)`, with a fixed vocabulary of events and reasons.
  - **`bootstrap/app.php`:**
    - prepend SecurityHeaders;
    - replace PreventRequestForgery with RequireCsrfToken;
    - exclude `pool_url` and `worker_name` from TrimStrings;
    - add `code` and `recovery_code` to `dontFlash`;
    - add a uniform 404 renderer (HTML and JSON, debug on or off);
    - redirect a signed-out visitor's 419 on an `auth` route to `/login`.
  - **SecurityHeaders:** the NFR-2 headers, the CSP from NFR-10, and `Cache-Control: no-store` for signed-in users.
  - **SecurityLog:** a `security` channel writing JSON to stderr.
  - **Error views:** generic 404, 419, 429 and 500 pages (10.2).
  - **Configuration:** `Model::shouldBeStrict()` outside production; `local` disk `serve => false`, which also removes the `storage.local` GET and `storage.local.upload` PUT routes.
  - **From task 2:** the framework `/up` health page loads cdn.jsdelivr.net and fonts.bunny.net, which breaks NFR-10. Replace it with a plain response that loads nothing from another origin, keeping the `/up` path (the health checks use it).
  - **From task 1:** remove the `setup` and `dev` scripts from composer.json. `setup` runs `key:generate` and `npm install`.
  - _Requirements: 4.2, 10.2, NFR-1, NFR-2, NFR-4, NFR-5, NFR-10_
  - _Owner: backend_
  - _Files: `bootstrap/app.php`, `app/Http/Middleware/SecurityHeaders.php`, `app/Http/Middleware/RequireCsrfToken.php`, `app/Support/SecurityLog.php`, `app/Providers/AppServiceProvider.php`, `config/logging.php`, `config/filesystems.php`, `config/hashing.php`, `resources/views/errors/**`, `composer.json` (scripts only), `tests/Feature/Baseline/**`_
  - _Depends: 3_
  - _Done when:_
    - The suite and Pint pass.
    - The backend's own tests show: the NFR-2 and NFR-10 headers on a page and on a 404; a POST without a token gets 419 with CSRF re-enabled; and the 404 bodies are identical for a missing route and for a denied model.

- [x] 5. Registration, sign-in, limiters and password rules
  - _Note (2026-12-08):_
    - 217 tests pass.
    - The list is SecLists `10k-most-common.txt` at commit `3c739ce9`: 10,001 entries, only 10 of them 12 characters or longer.
    - On Docker Desktop every client reaches PHP from the gateway IP, so the per-IP limit is effectively global on a reviewer's machine. The README documents this (task 18).
  - **CreateNewUser:** trim and lowercase the email; `unique`; name required, max 255, and the PlainText rule.
  - **PasswordValidationRules:** min 12, `confirmed`, and NotCommonPassword. NotCommonPassword reads `resources/security/common-passwords.txt`: the SecLists 10,000 most common, MIT. Keep the licence notice next to the file.
  - **Limiters (in AppServiceProvider):**
    - `login`: 5 per minute per lower(email)|IP, and 20 per minute per IP;
    - `two-factor`: 5 per minute and 20 per hour per `login.id`;
    - each has its own key prefix;
    - the `response()` callbacks log lockouts (NFR-11).
  - **Views and routes:**
    - register Fortify's login, register, confirm-password and two-factor-challenge views as minimal, functional Blade that follows the TD11 markup conventions;
    - minimal `app` and `guest` layouts;
    - `/` redirects to `/login` or `/miners`;
    - logout is POST.
  - **From task 1:** remove the `passkeys` limiter from FortifyServiceProvider, and remove `limiters.passkeys` and the `passkeys` block from config/fortify.php.
  - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 1.6, 1.7, 1.8, 1.9, 1.10, 2.10, 10.4, 10.5, 10.9, 10.10, NFR-11_
  - _Owner: backend_
  - _Files: `app/Actions/Fortify/**`, `app/Providers/FortifyServiceProvider.php`, `app/Providers/AppServiceProvider.php`, `app/Rules/NotCommonPassword.php`, `app/Rules/PlainText.php`, `resources/security/**`, `resources/views/layouts/**`, `resources/views/auth/**`, `resources/views/components/**`, `routes/web.php`, `config/fortify.php`, `config/auth.php`, `tests/Feature/AuthSmoke/**`_
  - _Depends: 4_
  - _Approval: downloading the SecLists common-password list into the repository (approved 2026-12-07 with group D)._
  - _Done when:_
    - The suite and Pint pass.
    - The backend's own tests show: register signs in; the 6th wrong login in a minute gets 429; a password from the list is rejected; and `Http::preventStrayRequests()` stays quiet.

- [x] 6. Two-factor authentication
  - _Note (2026-12-08):_
    - 245 tests pass.
    - The replay guard is bound as a singleton and used by both the challenge and setup confirmation.
    - The auth-event listener is registered with `Event::subscribe` and its methods are named `on*()`, so event discovery does not register them twice.
    - The setup-confirmation error lives in Fortify's `confirmTwoFactorAuthentication` error bag.
  - **Replay guard (ADR-30):** a custom `TwoFactorAuthenticationProvider` bound in AppServiceProvider. It finds the matched time step and stores it per HMAC(secret) in `Cache::store('database')` for 300 s.
  - **Settings page:** TwoFactorSettingsController and a page with three states (off, pending, on). The page shows:
    - the QR code as a data-URI `<img>` with alt text;
    - the secret as grouped text;
    - recovery codes, a regenerate button and a disable button.
  - **Page protection:** `password.confirm` and `Cache-Control: no-store`.
  - **From task 5:**
    - The User model still lacks `TwoFactorAuthenticatable`.
    - Map Fortify's status strings to readable messages in the status component.
    - When there is no `login.id`, key the `two-factor` limiter by IP (`2fa-min:ip:<ip>`) so that sessionless requests do not share one bucket.
  - **Event log:** the LogAuthenticationEvents listener (NFR-11) records failed sign-in, failed 2FA code, recovery code used, 2FA enabled, confirmed and disabled, and recovery codes regenerated. Verify the event class names in `vendor/`.
  - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 2.9, 2.11, 2.12, 10.3, NFR-11_
  - _Owner: backend_
  - _Files: `app/Support/TotpReplayGuardProvider.php`, `app/Http/Controllers/TwoFactorSettingsController.php`, `app/Listeners/LogAuthenticationEvents.php`, `app/Providers/AppServiceProvider.php`, `resources/views/settings/**`, `resources/views/auth/two-factor-challenge.blade.php`, `resources/views/components/status.blade.php`, `app/Models/User.php`, `app/Providers/FortifyServiceProvider.php`, `routes/web.php`, `tests/Feature/TwoFactorSmoke/**`_
  - _Depends: 5_
  - _Done when:_
    - The suite and Pint pass.
    - The backend's own test signs in through the challenge with a code from the fixed-clock engine, and the same code is refused on a second sign-in.

- [x] 6a. Follow-ups from tasks 5 and 6
  - _Note (2026-12-08):_
    - 335 tests pass.
    - The list is SecLists `xato-net-10-million-passwords-1000000.txt` at commit `3c739ce9`, filtered to 46,146 entries of 12–39 characters.
    - The replay guard takes a non-blocking per-secret lock.
    - A wrong setup-confirmation code is logged once.
    - Changing APP_NAME resets sessions and limiter counters once on an existing stack.
    - Two deviations, both reported: a comment-only edit in NotCommonPassword, and one read-only `git hash-object` run.
  - **Bigger common-password list (user decision 2026-12-08):**
    - Download the SecLists top-1,000,000 list and keep only entries of 12 or more characters in `resources/security/common-passwords.txt`.
    - Record the source URL, commit, filter and SHA-256 in the licence file.
  - **Replay guard race:** `TotpReplayGuardProvider::verify()` takes a cache lock per secret (database store). If the lock is not acquired, the code is refused, so two simultaneous requests with the same code cannot both pass.
  - **Issuer label:** set `APP_NAME="Miner Manager"` in `.env.example` and in the compose environment. It is the issuer shown in the QR code.
  - **Failed setup confirmation:** log a wrong code on the setup-confirmation form as `auth.two_factor_failed` / `invalid_code`, by binding a subclass of Fortify's ConfirmTwoFactorAuthentication action.
  - **Test factory:** add a `UserFactory::withTwoFactor()` state (TD10).
  - _Requirements: 10.9, 10.3, NFR-11_
  - _Owner: backend_
  - _Files: `resources/security/**`, `app/Support/TotpReplayGuardProvider.php`, `app/Actions/Fortify/**`, `app/Providers/AppServiceProvider.php`, `.env.example`, `docker-compose.yml` (APP_NAME line only), `database/factories/UserFactory.php`, `tests/Feature/TwoFactorSmoke/**`, `tests/Feature/AuthSmoke/**`_
  - _Depends: 6_
  - _Approval: downloading the SecLists top-1,000,000 list (approved 2026-12-08)._
  - _Done when:_
    - The suite and Pint pass.
    - The list has more than 1,000 entries, all of 12 or more characters.
    - A test shows a concurrent second verification of the same code is refused while the lock is held.
    - A wrong setup-confirmation code produces exactly one `auth.two_factor_failed` record.

- [x] 7. Pool URL parser and validation rule
  - _Note (2026-12-08):_
    - API: `PoolUrl::parse()` (throws), `tryParse()` and `failure()`; readonly `->value`, `->scheme`, `->host` and `->port`.
    - `StratumPoolUrl` is a non-implicit rule, so pair it with `required|string`.
    - Eleven PoolUrlCases rows labelled 5.2 are refused at rule 3 (format), not at the host rule. Task 13 reconciles the labels.
  - **`app/Support/PoolUrl.php`:** implements the grammar in design "PoolUrl rules" (ADR-32), checks the raw untrimmed string, exposes the canonical form as `->value`, and gives each rule its own message.
  - **`app/Rules/StratumPoolUrl.php`:** the validation rule that wraps it.
  - _Requirements: 5.1, 5.2, 5.3, 5.4, 5.5, 5.6_
  - _Owner: backend_
  - _Files: `app/Support/PoolUrl.php`, `app/Rules/StratumPoolUrl.php`, `tests/Unit/PoolUrlSmokeTest.php`_
  - _Depends: 6a_
  - _Done when:_
    - The suite and Pint pass.
    - The 2 valid and 5 invalid examples under Requirement 5 behave as listed in a smoke test.

- [x] 8. Miners: schema, models, policy, list, add and show
  - _Completed by task 9 (2026-12-08): the RouteInventoryTest lines are fixed and the `pool_change_logs_no_replace` trigger is added. The suite has 409 passed, 0 failed before task 9's own work._
  - _Note (2026-12-08):_
    - Built and verified: 71 MinersSmoke tests pass, and both seeders run in the production image.
    - The suite is not green yet: two harness assertions in `tests/Feature/Support/RouteInventoryTest.php` (lines 85 and 97) pick the first `{miner}` route, which is now `miners.show`. The two-line fix is part of task 9, and this box is ticked when task 9's suite passes.
    - **Lead decision:** add a third SQLite trigger that aborts `REPLACE INTO` / `INSERT OR REPLACE` on an existing audit id (6.4 says "any attempt"). Also part of task 9.
  - **Migrations:**
    - `miners` with an index on (user_id, id);
    - `pool_change_logs` with RESTRICT foreign keys, indexes on (miner_id, id) and (user_id), and SQLite BEFORE UPDATE and BEFORE DELETE triggers.
  - **Models:**
    - Miner: `$fillable`; its `pool_url` mutator stores the canonical form.
    - PoolChangeLog: `UPDATED_AT = null`; throws on `updating` and `deleting`.
    - User: `miners()` relation.
    - Factories for each, using documentation IPs and `example.com` hosts.
  - **MinerPolicy:** `denyAsNotFound()`, with SecurityLog `miner.access_denied`.
  - **MinerController and StoreMinerRequest** (name max 100 plus PlainText, `ip`, StratumPoolUrl, worker regex `\A[A-Za-z0-9._-]+\z` max 64):
    - index: scoped to the user, newest first, `paginate(25)`, with an empty state;
    - create and store, through the relation with `validated()`;
    - show: history 25 per page, newest first.
  - **Views:** minimal. Replace task 5's placeholder `GET /miners` route and view (keep the name `miners.index`). Delete the unused `resources/views/welcome.blade.php`, which has an inline `<style>`.
  - **From task 4:** `Model::shouldBeStrict()` is on outside production, so tests throw on non-fillable attributes and on lazy loading.
  - **From task 2:** the app image has no dev dependencies, so Faker is missing. DemoSeeder and PerformanceSeeder must not use `fake()` or factories that need it; build rows with explicit values.
  - **Seeders:**
    - DemoSeeder creates a demo user with a random password and prints it once.
    - PerformanceSeeder creates 100 miners with 100 audit rows each.
  - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8, 3.9, 4.2, 6.4, 6.6, 10.10, NFR-5, NFR-7_
  - _Owner: backend_
  - _Files: `database/migrations/*_create_miners_table.php`, `database/migrations/*_create_pool_change_logs_table.php`, `database/factories/**`, `database/seeders/**`, `app/Models/**`, `app/Policies/MinerPolicy.php`, `app/Http/Controllers/MinerController.php`, `app/Http/Requests/StoreMinerRequest.php`, `resources/views/miners/**`, `resources/views/welcome.blade.php` (delete), `routes/web.php`, `tests/Feature/MinersSmoke/**`_
  - _Depends: 7_
  - _Done when:_
    - The suite and Pint pass.
    - The backend's own tests show: the list holds only the user's miners; another user's miner gets 404; a query-builder update of `pool_change_logs` throws.

- [x] 9. Pool URL change with rate limit and audit log
  - _Note (2026-12-08): 448 tests pass. Live check: a change wrote its history row, and the 6th quick request got 429 with exactly one `pool_change.rate_limited` record. The 429 page has its own wording for this route._
  - **Finish task 8 first:**
    - In RouteInventoryTest lines 85 and 97, select the route by name: `->first(fn (RoutingRoute $route) => $route->getName() === 'inventory.miner.pool')`.
    - Add the `pool_change_logs_no_replace` trigger (`BEFORE INSERT … WHEN EXISTS (SELECT 1 FROM pool_change_logs WHERE id = NEW.id)`) to the existing pool_change_logs migration, plus a test that raw `REPLACE INTO` aborts.
  - **Route:** `PATCH /miners/{miner}/pool-url` (`miners.pool-url.update`) with `auth`, `throttle:pool-change` and `can:update,miner`, in that order. Use the MinerPoolUrlController and UpdateMinerPoolUrlRequest, which validates only `pool_url`.
  - **ChangeMinerPoolUrl action:**
    1. Open a transaction.
    2. Compare canonical forms; if they are equal, return Unchanged.
    3. Run the conditional `UPDATE … WHERE pool_url = old`. Zero rows throws PoolUrlChangedConcurrently.
    4. Insert the audit row with `$request->ip()`. No trusted proxies.
  - **`pool-change` limiter:** 5 per minute per user ID. Its `response()` logs `pool_change.rate_limited` and returns a 429.
  - **Feedback:** flash messages from design "Error handling"; a change form on the miner page.
  - _Requirements: 4.1, 4.3, 4.4, 4.5, 4.6, 4.7, 4.8, 6.1, 6.2, 6.3, 6.5, NFR-5_
  - _Owner: backend_
  - _Files: `app/Http/Controllers/MinerPoolUrlController.php`, `app/Http/Requests/UpdateMinerPoolUrlRequest.php`, `app/Actions/ChangeMinerPoolUrl.php`, `app/Exceptions/PoolUrlChangedConcurrently.php`, `app/Providers/AppServiceProvider.php`, `resources/views/miners/**`, `resources/views/errors/429.blade.php`, `routes/web.php`, `database/migrations/2026_12_08_000003_create_pool_change_logs_table.php` (third trigger only), `tests/Feature/MinersSmoke/AuditLogAppendOnlyTest.php`, `tests/Feature/Support/RouteInventoryTest.php` (the two lines only), `tests/Feature/PoolChangeSmoke/**`_
  - _Depends: 8_
  - _Done when:_
    - The suite and Pint pass.
    - The backend's own tests show: an owner's change writes exactly one audit row; the 6th request in a minute gets 429 and changes nothing.

- [x] 10. Profile picture upload and serving
  - _Note (2026-12-08):_
    - 553 tests pass; the mutation checks made the matching tests fail every time.
    - The upload rules start with `bail`, so each rejection has one message and one log reason.
    - `NotPhpFileName` also rejects trailing dots or spaces and names cut at a NUL byte. Laravel's own list lacks `.php6`.
    - User.php uses a default attribute instead of a cast; a cast breaks strict mode in 13.45.
    - The live check ran in a throwaway project before the user's scope change, and was removed with `down -v`.
    - The mutation run briefly edited `SecurityHeaders.php`, which is outside the task's file list. The file was restored.

- [x] 10a. Keep the picture URL out of the session's "previous URL"
  - **Problem (task 10):** the navigation avatar is a GET in the web group, so StartSession stores the picture URL as `_previous.url`. A validation failure on any form, when the browser sends no Referer, then redirects to the picture instead of the form. Task 10 fixed this for the upload form only.
  - **General fix:** a subclass of `Illuminate\Session\Middleware\StartSession` whose `storeCurrentUrl()` skips the `profile-pictures.show` route, swapped into the web group in bootstrap/app.php. Verify the method name and signature in vendor.
  - _Requirements: 7.1, NFR-6_
  - _Owner: backend_
  - _Files: `app/Http/Middleware/StartSession.php`, `bootstrap/app.php` (the swap only), `tests/Feature/ProfileSmoke/PreviousUrlTest.php`_
  - _Depends: 10_
  - _Done when:_
    - The suite and Pint pass.
    - A test loads a page and then the avatar, posts an invalid add-miner form with no Referer, and is redirected to `/miners/create`, not to the picture.
  - **Storage:** a migration adding `users.profile_picture_path`, and a `profile_pictures` disk (`storage/app/private/profile-pictures`, no `url`, no `serve`, `throw` true).
  - **From task 9:**
    - `resources/views/components/form-field.blade.php` renders `{{ $value }}` on an array from `old()`. A POST with `pool_url[]=x` makes the next add-miner page return 500. Render only string values.
    - In config/database.php, set the sqlite connection's `busy_timeout` to 5000 and `transaction_mode` to `IMMEDIATE`, so concurrent writes wait instead of failing with SQLITE_BUSY (verify the Laravel 13 key names).
  - **Validation:** UpdateProfilePictureRequest; its `failedValidation` logs `upload.rejected`.
  - **User decision (2026-12-08, ADR-36):**
    - Reject a client name ending in a PHP-executable extension with an explicit, readable check (7.11).
    - `ImageSanitizer::assertNoPhpCode()` rejects raw bytes containing `<?php` (any case) or `__HALT_COMPILER` before decoding (7.12).
    - Add the reasons `php_extension` and `php_code` to the SecurityLog vocabulary, and refresh its docblock's list of callers.
  - **ImageSanitizer:** follows the design sketch: header gate, then type-specific GD decode, then a new canvas fitted within 512 px, then WebP q80.
  - **StoreProfilePicture:**
    1. Store the new file as `Str::random(40).'.webp'`.
    2. Update the database row.
    3. Delete the old file after commit.
    4. If the update fails, delete the new file.
  - **Serving:** `GET /profile-pictures/{user}` with the 7.8 and 10.7 headers. ProfileController shows the page; UserPolicy `viewProfilePicture` uses `denyAsNotFound()`.
  - **Limits and navigation:** a `profile-picture` limiter, 10 per minute per user; an avatar in the navigation.
  - _Requirements: 7.1, 7.2, 7.3, 7.4, 7.5, 7.6, 7.7, 7.8, 7.9, 7.10, 7.11, 7.12, 10.6, 10.7, NFR-4, NFR-5_
  - _Owner: backend_
  - _Files: `database/migrations/*_add_profile_picture_path_to_users_table.php`, `config/filesystems.php`, `app/Http/Requests/UpdateProfilePictureRequest.php`, `app/Support/ImageSanitizer.php`, `app/Actions/StoreProfilePicture.php`, `app/Exceptions/ImageRejected.php`, `app/Http/Controllers/ProfileController.php`, `app/Http/Controllers/ProfilePictureController.php`, `app/Policies/UserPolicy.php`, `app/Providers/AppServiceProvider.php`, `resources/views/profile/**`, `resources/views/layouts/**`, `routes/web.php`, `app/Support/SecurityLog.php` (the two new reasons and its docblock), `app/Models/User.php` (hidden/cast for the new column only), `resources/views/components/form-field.blade.php` (array guard only), `config/database.php` (sqlite busy_timeout and transaction_mode only), `tests/Feature/ProfileSmoke/**`_
  - _Depends: 9_
  - _Done when:_
    - The suite and Pint pass.
    - The backend's own tests show: a PHP script named `.jpg` is rejected and nothing is stored; a real JPEG named `photo.jpg` with `<?php` in a COM segment is rejected; a real PNG named `photo.php` is rejected; a real PNG is stored as a 40-character name plus `.webp` whose bytes start with `RIFF…WEBP`.

## Group 3: Traceability tests
These follow design "Testing strategy" (TS0–TS9), "TS8 confirmations" and the traceability tables. Each test method is named `test_<id>_…` and tagged `#[Group('req-<id>')]`. Each done-when means: the suite passes, or each failing test is reported with the defect it shows.

- [x] 11a. Test-harness carry-overs
  - _Note (2026-12-08): 565 tests pass. The shared helper API is recorded in design.md, "Shared harness API (task 11a)"._
  - **From task 6:** `freshBrowser()` must also reset the ResponseFactory singleton, which otherwise saves the intended URL into the previous browser's session. Merge the generic helpers from `tests/Feature/TwoFactorSmoke/InteractsWithTwoFactor.php` into the shared support.
  - **From task 5:** move the `freshBrowser()` and `flashedErrors()` workarounds from `tests/Feature/AuthSmoke/InteractsWithFreshBrowsers.php` into `tests/TestCase.php`. `startNewBrowserRequest()` leaves a stale `redirect` singleton and cached route controllers, and the `json` session serialization turns `errors` into a plain array.
  - **From task 4:** add `LOG_SECURITY_STREAM` (`php://memory`) to `TestEnvironmentTest::FORCED` and the matching `<server>` line to phpunit.xml. Drop the stale `storage.local` entry from `RouteInventory::NON_HTML_GET_ROUTES`.
  - _Requirements: 8.5_
  - _Owner: test_
  - _Files: `phpunit.xml` (the one `<server>` line), `tests/Feature/Meta/TestEnvironmentTest.php` (FORCED list only), `tests/Support/RouteInventory.php`, `tests/TestCase.php`, `tests/Feature/AuthSmoke/InteractsWithFreshBrowsers.php`, `tests/Feature/TwoFactorSmoke/InteractsWithTwoFactor.php`_
  - **From task 10:** add `profile-pictures.show` to `RouteInventory::NON_HTML_GET_ROUTES`; it returns an image, not an HTML page.
  - _Depends: 10a_
  - _Done when:_ the suite passes, and the existing AuthSmoke and TwoFactorSmoke tests use the shared helpers.

- [x] 11b. Tests: registration, sign-in and sessions
  - _Note (2026-12-08):_
    - 591 tests pass.
    - Mutation checks: every behaviour the new tests cover was deliberately broken once, and each break made the matching tests fail.
    - Lead decisions:
      - Successful sign-ins count toward the 5-per-minute limit, which is the literal reading of 1.7.
      - Remember-me is not provided (design A9), so it goes to task 10b.

- [x] 10b. Ignore "remember me" on sign-in
  - _Note (2026-12-08): the IgnoreRememberMe middleware runs on `login.store` and `register.store`. Lead decision: one task 11b test, `test_1_9_old_session_and_remember_me_cookies_grant_no_access_after_sign_out`, needed a remember cookie as its precondition. Its remember-me half is dropped in task 11c (option a)._
  - Fortify accepts `remember=1` on POST /login, but the design (assumption A9) provides no remember-me option.
  - Make sign-in ignore the `remember` input so no remember-me cookie is ever issued. Prefer a Fortify-supported hook, checked in vendor; otherwise use a small middleware on `login.store`.
  - Also ignore `remember` on the 2FA path (`login.remember` in the session).
  - _Requirements: 1.5, 1.9_
  - _Owner: backend_
  - _Files: `app/Providers/FortifyServiceProvider.php`, `app/Http/Middleware/**` (new file only), `bootstrap/app.php` or `routes/web.php` (registration only), `tests/Feature/AuthSmoke/RememberMeIgnoredTest.php`_
  - _Depends: 11b_
  - _Done when:_
    - The suite and Pint pass.
    - A test signs in with `remember=1` (with and without 2FA) and sees no `remember_web_*` cookie and a null `remember_token`.
  - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 1.6, 1.7, 1.8, 1.9, 1.10, 10.5, 10.9, 10.10_
  - _Owner: test_
  - _Files: `tests/Feature/Auth/**`_
  - _Depends: 11a_
  - _Done when:_ the suite passes, or each failing test is reported with the defect it shows.

- [x] 11c. Tests: CSRF, security headers, escaping, route inventory, error page, no outbound calls
  - **First, from task 10b:** in `tests/Feature/Auth/SessionLifecycleTest.php`, drop the remember-me half of `test_1_9_old_session_and_remember_me_cookies_grant_no_access_after_sign_out` and keep the old-session-cookie checks (rename the test accordingly). RememberMeIgnoredTest proves the cookie is never issued.
  - Also covers NFR-1b (passwords stored as Argon2id hashes; a password longer than 72 bytes is checked in full) and NFR-1c (session cookie HttpOnly and SameSite=Lax), which had no owner.
  - _Requirements: 10.2, 10.8, NFR-1, NFR-2, NFR-10_
  - _Owner: test_
  - _Files: `tests/Feature/Auth/SessionLifecycleTest.php` (that one test only), `tests/Feature/Security/PasswordHashingTest.php`, `tests/Feature/Security/SessionCookieTest.php`, `tests/Feature/Security/CsrfProtectionTest.php`, `tests/Feature/Security/SecurityHeadersTest.php`, `tests/Feature/Security/OutputEscapingTest.php`, `tests/Feature/Security/RouteInventoryTest.php`, `tests/Feature/Security/ErrorPageTest.php`, `tests/Feature/Security/NoOutboundCallsTest.php`_
  - _Depends: 10b_
  - _Done when:_
    - The suite passes, or each failing test is reported with the defect it shows.
    - The CSRF test is proven to fail when RequireCsrfToken is removed from the stack (state how).

- [x] 12a. Tests: 2FA setup and the sign-in challenge
  - _Note (2026-12-08): 652 tests pass; no defects found. A password confirmation exactly 900 s old is still accepted; 901 s is refused._
  - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.11, 2.12_
  - _Owner: test_
  - _Files: `tests/Feature/TwoFactor/TwoFactorSetupTest.php`, `tests/Feature/TwoFactor/TwoFactorChallengeTest.php`_
  - _Depends: 11c_
  - _Done when:_ the suite passes, or each failing test is reported with the defect it shows.

- [x] 12b. Tests: replay, recovery codes, challenge limits and authentication event logs
  - _Note (2026-12-08):_
    - 669 tests pass; no defects found.
    - The tests are in TotpReplayTest, RecoveryCodeTest and ChallengeLimitTest, not TwoFactorChallengeTest as the design table says.
    - SecurityEventLogTest has a section ready for the NFR-5 cases from tasks 13b and 14b. It uses the `TwoFactorScenarios` constants, and setUp freezes time at START with REMOTE_ADDR set to self::IP.
  - _Requirements: 2.8, 2.9, 2.10, 10.3, 10.4, NFR-11_
  - _Owner: test_
  - _Files: `tests/Feature/TwoFactor/TotpReplayTest.php`, `tests/Feature/TwoFactor/RecoveryCodeTest.php`, `tests/Feature/TwoFactor/ChallengeLimitTest.php`, `tests/Feature/Security/SecurityEventLogTest.php`_
  - _Depends: 12a_
  - _Done when:_
    - The suite passes, or each failing test is reported with the defect it shows.
    - The replay tests cover a current-step replay and a next-step replay (TH15).

- [x] 13a. Tests: pool URL rules, adding and listing miners
  - _Note (2026-12-08):_
    - 996 tests pass; no defects found.
    - The 11 rows refused at rule 3 are now labelled 5.1, and a self-test keeps labels in step with `PoolUrl::failure()`.
    - C1 control characters in a pool URL are refused with the format message, not the control-character message. They are still refused, so this is accepted.
  - **From task 7:** eleven `PoolUrlCases` rows labelled 5.2 are refused at rule 3 (format), not at the host rule. Correct their criterion labels.
  - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8, 3.9, 5.1, 5.2, 5.3, 5.4, 5.5, 5.6, 10.10_
  - _Owner: test_
  - _Files: `tests/Unit/Rules/StratumPoolUrlTest.php`, `tests/Feature/Miners/CreateMinerTest.php`, `tests/Feature/Miners/MinerListTest.php`, `tests/Support/PoolUrlCases.php` (labels only)_
  - _Depends: 12b_
  - _Done when:_ the suite passes, or each failing test is reported with the defect it shows.

- [x] 13b. Tests: ownership, pool change and its rate limit
  - _Note (2026-12-08): 1106 tests pass; no defects found. `--group=req-8.1` runs exactly the standalone 8.1 test._
  - _Requirements: 4.1, 4.2, 4.3, 4.4, 4.5, 4.6, 4.7, 4.8, 8.1, NFR-5_
  - _Owner: test_
  - _Files: `tests/Feature/Miners/MinerOwnershipTest.php`, `tests/Feature/Miners/ChangePoolUrlTest.php`, `tests/Feature/Miners/PoolChangeRateLimitTest.php`, `tests/Feature/Security/SecurityEventLogTest.php`_
  - _Depends: 13a_
  - _Done when:_
    - The suite passes, or each failing test is reported with the defect it shows.
    - `php artisan test --group=req-8.1` runs the standalone 8.1 test and it passes.

- [x] 13c. Tests: audit log and performance
  - _Note (2026-12-08): 1161 tests pass; no defects found. NFR-7 medians in the built image: list 2.2 ms, miner page 3.2 ms (limit 500 ms). The TH01 guard covers every `{miner}` route, and its negative control shows it catches three different kinds of bypass._
  - **From task 13b (TH01):** add `tests/Feature/Miners/EveryMinerRouteTest.php`. It loops over `RouteInventory::withParameter('miner')`: every `{miner}` route, current or future, must answer another user's miner exactly like a missing one (404), change nothing and write no audit row.
  - _Requirements: 4.2, 6.1, 6.2, 6.3, 6.4, 6.5, 6.6, NFR-7_
  - _Owner: test_
  - _Files: `tests/Feature/Audit/**`, `tests/Feature/Performance/**`, `tests/Feature/Miners/EveryMinerRouteTest.php`_
  - _Depends: 13b_
  - _Done when:_ the suite passes, or each failing test is reported with the defect it shows.

- [x] 14a. Tests: what an upload accepts and rejects
  - _Note (2026-12-08): 1238 tests pass; no defects found. `--group=req-8.2` and `--group=req-8.3` run the standalone tests. The 413 above 12 MB cannot be seen in-process; task 22 checks it with curl._
  - **From task 10:** update the `ImageFixtures` docblocks. Under ADR-36, B1–B5 and A8 are rejected; only "PNG named photo.jpg sent as image/gif" is accepted. Reuse `tests/Feature/ProfileSmoke/InteractsWithProfilePictures.php` where it helps.
  - Follow ADR-36: B1–B4, B3b, A8 and B5 are now *rejected* cases. B6 (marker compressed in a PNG `zTXt` chunk) and B2 without PHP (EXIF GPS only) prove neutralisation and EXIF stripping. Add the B6 builder to `tests/Support/ImageFixtures.php`.
  - _Requirements: 7.1, 7.2, 7.3, 7.4, 7.5, 7.6, 7.11, 7.12, 8.2, 8.3, NFR-4_
  - _Owner: test_
  - _Files: `tests/Feature/Profile/ProfilePictureUploadTest.php`, `tests/Support/ImageFixtures.php`, `tests/Unit/Support/ImageFixturesTest.php`_
  - _Depends: 13c_
  - _Done when:_
    - The suite passes, or each failing test is reported with the defect it shows.
    - `--group=req-8.2` and `--group=req-8.3` each run their standalone test.
    - The fixtures are generated at test time; no binary files are committed (ADR-31).

- [x] 14b. Tests: picture storage, serving and upload limits
  - _Note (2026-12-08): 1251 tests pass; no defects found. The 7.10 and 10.6 tests are in ProfilePictureStorageTest. 7.7 still needs task 22's curl of `/storage/<name>`._
  - _Requirements: 7.7, 7.8, 7.9, 7.10, 10.6, 10.7, NFR-5_
  - _Owner: test_
  - _Files: `tests/Feature/Profile/ProfilePictureAccessTest.php`, `tests/Feature/Profile/ProfilePictureStorageTest.php`, `tests/Feature/Security/SecurityEventLogTest.php`_
  - _Depends: 14a_
  - _Done when:_ the suite passes, or each failing test is reported with the defect it shows.

- [x] 15. Tests: privacy, logs, repository hygiene and code style
  - _Note (2026-12-08): 1258 tests pass; no defects found. Lead accepted the column judgement calls: email_verified_at (unused, null), remember_token (session mechanism), and miner name and pool URLs (configuration). Left for task 22: the compose half of 10.1, and a secret scan of the whole tree._
  - _Requirements: 10.1, NFR-3, NFR-4, NFR-9_
  - _Owner: test_
  - _Files: `tests/Feature/Privacy/**`, `tests/Feature/Meta/RepositoryHygieneTest.php`, `tests/Feature/Meta/CodeStyleTest.php`_
  - _Depends: 14b_
  - _Done when:_ the suite passes, or each failing test is reported with the defect it shows.

- [x] 15a. Test tidy-up after the harness move
  - _Note (2026-12-08): 1258 tests pass; the empty trait is deleted. tests/Unit/PoolUrlSmokeTest.php still has a stale docblock ("traceability tests come in task 13"), left for later._
  - Drop `use InteractsWithFreshBrowsers` from LoginRateLimitTest, RegistrationTest, SignInTest, TwoFactorRateLimitTest and PreviousUrlTest, then delete the empty trait.
  - Update the stale comments in:
    - TwoFactorSettingsTest:211-213 (switch it to `freshBrowser()` if that is simpler);
    - AddMinerTest:277;
    - PoolChangeAtomicityTest:114;
    - TwoFactorSignInTest:184;
    - PreviousUrlTest:33 and :215;
    - the comment on the `LOG_SECURITY_STREAM` env line in phpunit.xml;
    - the RouteInventoryTest class docblock.
  - **From task 13a:** in `tests/Support/PoolUrlCases.php`, fix the `// 5.2 host` section comment and the source text of the rows labelled "PoolUrl rule 4" that rule 3 refuses, and update the `invalid()` docblock.
  - Replace TwoFactorRateLimitTest's private duplicates with `withPendingTwoFactorLogin()` and `useFixedTwoFactorClock()`.
  - _Requirements: 8.5_
  - _Owner: test_
  - _Files: `tests/Feature/AuthSmoke/**`, `tests/Feature/TwoFactorSmoke/**`, `tests/Feature/MinersSmoke/AddMinerTest.php`, `tests/Feature/PoolChangeSmoke/PoolChangeAtomicityTest.php`, `tests/Feature/ProfileSmoke/PreviousUrlTest.php`, `tests/Feature/Support/RouteInventoryTest.php`, `tests/Support/PoolUrlCases.php` (comments and docblock only), `phpunit.xml` (comment only)_
  - _Depends: 15_
  - _Done when:_ the suite and Pint pass, and no test file uses or mentions `InteractsWithFreshBrowsers`.

## Group 4: Interface and documentation

- [x] 16a. Visual design: tokens, layouts, shared components, sign-in pages and error pages
  - _Note (2026-12-08):_
    - 1258 tests pass and the CSS builds in the image.
    - Every text colour pair has a contrast of at least 4.6:1.
    - Focus outline: 3 px amber (#a85400), offset 2 px.
    - The nav label stays "Two-factor authentication".
    - The screenshots and the real keyboard walk-through are done in task 22.
  - Build a small Tailwind token set, then restyle: the `app` and `guest` layouts (navigation with avatar), the components (form field, error summary focused on load, `role="status"` flash), sign-in, register, confirm password, the 2FA challenge, and the error pages.
  - Meet WCAG 2.2 AA (NFR-6).
  - **Keep the contracts:** route names, field names and element IDs (TD11); no `{!! !!}`; no external fonts or CDNs (NFR-10).
  - **CSP limits:** no inline `<script>` and no `style=""` attributes.
  - **From task 6a:** use the product name "Miner Manager" in page titles and headings.
  - **From task 5:** keep the element IDs, `data-user-name`, `#error-summary` and the autocomplete values that the AuthSmoke tests check.
  - **From task 4:** ErrorPagesTest scans `resources/views/errors/*` and forbids `<style`, `style=`, `<script`, `<link`, `http`, `config(`, `env(` and `{!!`. Only the 429 view may read `$exception`. Load CSS with `@vite`.
  - _Requirements: NFR-6, NFR-10_
  - _Owner: frontend_
  - _Files: `resources/css/**`, `resources/js/**`, `resources/views/layouts/**`, `resources/views/components/**`, `resources/views/auth/**`, `resources/views/errors/**`, `public/favicon.ico`_
  - _Depends: 15a_
  - _Done when:_
    - The suite passes, which shows no contract regression.
    - The report describes the keyboard order and focus style of each page.
    - Screenshots are taken later, in task 22, for the UI review in task 26.

- [x] 16b. Visual design: miner pages, profile and 2FA settings
  - _Note (2026-12-08): 1258 tests pass. Tables scroll inside focusable, labelled regions (`.table-scroll`, minimum width 44rem). In task 22, check at 375 px that the page itself never scrolls sideways._
  - Restyle the miner list, add miner, the miner page (pool form, history, pagination partial), the profile page and the 2FA settings page with the 16a tokens and components.
  - The same contracts and CSP limits as 16a.
  - _Requirements: 2.1, 3.8, 7.1, NFR-6, NFR-10_
  - _Owner: frontend_
  - _Files: `resources/views/miners/**`, `resources/views/profile/**`, `resources/views/settings/**`_
  - _Depends: 16a_
  - _Done when:_
    - The suite passes.
    - The report describes a keyboard-only walk through 2FA setup, adding a miner, changing a pool and uploading a picture.

- [x] 17. Tests: accessibility markup
  - _Note (2026-12-08):_
    - 11 tests: 1268 pass, and 1 fails on purpose because the error pages have no skip link.
    - Lead decision: fix it in task 16c.
    - Error pages are exempt from having a nav: the error layout is standalone and reads no session.

- [x] 16c. Skip link on error pages
  - _Note (2026-12-08): 1269 tests pass, 0 failures._
  - In `resources/views/errors/layout.blade.php`, make `<a href="#main" class="skip-link">Skip to main content</a>` the first element in `<body>`, and add `id="main"` to `<main>`. The layout must still read no session.
  - _Requirements: NFR-6_
  - _Owner: frontend_
  - _Files: `resources/views/errors/layout.blade.php`_
  - _Depends: 17_
  - _Done when:_ the suite passes with 0 failures (1269 tests), including `test_nfr6_error_pages_have_skip_link_to_main_content`.
  - _Requirements: NFR-6_
  - _Owner: test_
  - _Files: `tests/Feature/Accessibility/**`_
  - _Depends: 16b_
  - _Done when:_ the suite passes, or each failing test is reported with the defect it shows.

- [x] 18a. README: overview, running the app and running the tests
  - _Note (2026-12-08): README.md was created and its links resolve. The clone URL was a `<repo-url>` placeholder until task 31, which filled it in. The minimum Compose version is 2.17, not checked against the release notes._
  - **Sections:**
    - what the app is;
    - **Run it:** the two Docker commands, changing the port, the first-build time, and troubleshooting (clock drift for TOTP, port in use);
    - **Tests:** the test command and `--group=req-8.1`, `req-8.2` and `req-8.3`;
    - **Where the spec lives** (`.kiro/`).
  - **From task 2:**
    - the minimum Compose version (verify: `depends_on.restart` needs 2.17 or later, `run --build` 2.13, `up --wait` 2.1.1);
    - `APP_PORT`, including the PowerShell form;
    - about one minute for the first build;
    - expected log noise: two FPM user/group NOTICE lines and nginx's "buffered to a temporary file" warning on uploads.
  - _Requirements: 9.1, NFR-8_
  - _Owner: backend (the lead reviews it against the TS6 checklist)_
  - _Files: `README.md`_
  - _Depends: 17_
  - _Done when:_ the commands match the compose files, and every relative link resolves (checked by a script, output in the report).

- [x] 18b. README: how each protection works, privacy notes and known limits
  - _Note (2026-12-08): 93 relative links: 0 broken, 0 bad line anchors (checked by the scratchpad script `links2.py`). The lead accepted the README's production notes for RR2, RR4, RR5 and RR6. Line anchors go stale whenever the linked code changes, so rerun the link check in task 22 and before task 29._
  - **How each protection works,** with links to the code:
    - 2FA setup, challenge, recovery codes and the replay guard;
    - ownership and the uniform 404;
    - the pool URL rules, with examples;
    - the rate limits;
    - the audit log: fields, atomicity, append-only enforcement, and the note that the recorded IP is the Docker gateway;
    - every upload layer, so the reader can see in the code how a PHP file renamed `.jpg` is handled;
    - security headers and CSP.
  - **From task 10:** link the upload layers in this order:
    1. `app/Rules/NotPhpFileName.php`;
    2. `ImageSanitizer::assertNoPhpCode()`;
    3. the Form Request rules;
    4. `ImageSanitizer::toWebp()`;
    5. `StoreProfilePicture`, which stores under a random name on the private disk;
    6. `ProfilePictureController::HEADERS` and `UserPolicy`.
  - **Privacy notes** (P4, P6, P8) and **known limits** (RR1–RR7, as decided by then).
  - _Requirements: 9.2, 9.3, 9.4_
  - _Owner: backend (the lead reviews it against the TS6 checklist)_
  - _Files: `README.md`_
  - _Depends: 18a_
  - _Done when:_ every relative link and line anchor in README.md resolves to an existing file and line (checked by a script, output in the report).

- [x] 19. Tests: README and criteria coverage
  - _Note (2026-12-08):_
    - 1285 tests pass, and all 94 criteria have a test group.
    - ReadmeTest checks the 81 links inside the image. The 12 links into `.kiro/` and the compose files are checked in task 22 with the scratchpad `links2.py` (or the dev overlay).
  - Add `tests/criteria.txt`, listing every ID in requirements.md: 1.1–1.10, 2.1–2.12, 3.1–3.9, 4.1–4.8, 5.1–5.6, 6.1–6.6, 7.1–7.12, 8.1–8.5, 9.1–9.4, 10.1–10.10 and NFR-1–NFR-12.
  - CriteriaCoverageTest fails if any ID has no `req-` group.
  - ReadmeTest checks the sections and links required by 9.1–9.4 and NFR-8.
  - **From task 18a:** `.kiro` is not in the test image, so ReadmeTest cannot resolve `.kiro/...` links. Skip those links and report them, or check them at the gate.
  - _Requirements: 8.4, 9.1, 9.2, 9.3, 9.4, NFR-8_
  - _Owner: test_
  - _Files: `tests/criteria.txt`, `tests/Feature/Meta/CriteriaCoverageTest.php`, `tests/Feature/Meta/ReadmeTest.php`_
  - _Depends: 18b_
  - _Done when:_ the suite passes with CriteriaCoverageTest green.

- [x] 20. Refresh steering from the built code
  - _Note (2026-12-08): versions in tech.md now match the lockfiles; structure.md matches the real layout. The commands are run in task 22._
  - Update tech.md (versions from `composer.lock` and `package-lock.json`, and the commands as actually run) and structure.md (the real layout).
  - _Requirements: —_
  - _Owner: lead_
  - _Files: `.kiro/steering/tech.md`, `.kiro/steering/structure.md`_
  - _Depends: 19_
  - _Done when:_ every version in tech.md matches the lockfiles. The commands are run in task 22.

- [x] 21. Optional: GitHub Actions CI
  - _Note (2026-12-08):_
    - `ci.yml` has the jobs lint, test and smoke; `security-gate.yml` has the job security-gate. Actions are pinned by SHA and zizmor reports nothing. Nothing has run on GitHub yet.
    - The security-engineer template does not exist in this plugin version, so the job follows the minimum scan set in the security-workflow skill.
    - Open questions for task 25: should `npm audit` include dev packages (with `--omit=dev` it audits nothing today), and the zizmor threshold (kept at medium).
  - **Jobs:**
    - Pint;
    - the test suite;
    - a smoke job (`up --wait` plus curl checks);
    - the required `security-gate` job from the security-engineer template (gates.md).
  - **Hardening:** `permissions: contents: read`, actions pinned by SHA, no secrets.
  - **From task 2:** the smoke job reuses task 2's curl checks. It looks for nginx's body marker (`<center>nginx</center>`), because a 404 status alone cannot tell nginx from Laravel.
  - Validate the workflow files locally (static checks only); never trigger a run and never start the stack.
  - _Requirements: NFR-12, 8.5_
  - _Owner: cicd_
  - _Files: `.github/workflows/**`_
  - _Depends: 19_
  - _Done when:_ the workflow files pass the local validation listed in the report.

## Group 5: Verification gates (Phase 5)

_User decision (2026-12-08): gates 23 (code review), 25 (security review and scans) and 26 (UI review) only read the code, so they run in parallel once task 22 passes. The stack that task 22 starts stays up for 25's local checks and 26's review. Their findings are merged afterwards into fix tasks. Gate 27 runs after all three._

- [x] 22. Gate 1: tests and traceability (run mode), plus smoke checks on the running stack
  - _Result (2026-12-08): PASS._
    - Suite: 1285 tests pass and all 94 IDs are covered. Pint is clean.
    - Live checks on 127.0.0.1:8001 all pass: headers, nginx 404s, 413, upload pipeline, rate limit with one clean JSON log line, 10a redirect, and the README links (93 OK).
    - Findings: low and info only (README wording on log noise; info notes for task 25).
    - Not run: the fresh-clone run, `down` and `down -v`. They move to task 30.
    - The stack is still running on 8001.
  - **Suite:** run the full suite. Compare `--list-groups` with `tests/criteria.txt`. No skipped tests.
  - **curl checks against http://localhost:8000:**
    - `/x.php`, `/index.php`, `/storage/x` and `/.env` return 404;
    - `/login` carries the NFR-2 and NFR-10 headers;
    - a signed-in 2.5 MB upload gets a field error;
    - a 13 MB upload gets 413.
  - **Compose checks:** `docker compose config` matches 10.1, NFR-12 and ADR-33.
  - **Port:** use 8000 if it is free; otherwise `APP_PORT=8001`, and record it (task 2 note).
  - **Upload checks moved here from task 10 (user rule, 2026-12-08):**
    - sign in and upload a real image: it is stored as `<40 characters>.webp` under `storage/app/private/profile-pictures`;
    - `curl -i` the picture route shows the 7.8 and 10.7 headers;
    - a PHP file named `shell.jpg` and a real JPEG with `<?php` inside are rejected;
    - `/storage/app/private/profile-pictures/<name>` returns 404 from nginx.
  - **Live checks moved here from earlier tasks:**
    - a pool change writes its history row, and the 6th quick request gets 429 with one `pool_change.rate_limited` log line;
    - a security event from an FPM request shows as one clean JSON line in `docker compose logs app` (task 4 follow-up).
  - **For the UI review (task 26):** keep the stack running. The ui-reviewer takes its own screenshots at 375 px and 1440 px.
  - **Commands:** run every command in tech.md once (task 20), and every README command verbatim:
    - up;
    - DemoSeeder and PerformanceSeeder;
    - logs, and the `"channel":"security"` filters in bash and PowerShell;
    - the `APP_PORT` override;
    - down and down -v.
  - **README link check:** rerun the README link and line-anchor check on the final tree.
  - **Check the README notes:** the two FPM NOTICE lines and the nginx "buffered" line appear as described.
  - **From task 11c:** the tests call `withoutVite()`, so check on the running stack that the built CSS and JS `<link>`/`<script>` tags are same-origin and allowed by the CSP.
  - _Requirements: all criteria; 7.7, 10.1 and NFR-12 at runtime_
  - _Owner: test_
  - _Files: none (report only)_
  - _Depends: 20, 21_
  - _Done when:_ the gates.md "Tests and traceability" pass condition is met, with command output in the report.

- [x] 23. Gate 2: code review
  - _Result (2026-12-08): PASS, with no critical or high findings._
    - Medium: M1 password confirmation has no throttle or failure log; M2 the hourly 2FA cap counts correct codes; M3 the compose half of 10.1 and NFR-12 are not tested; M4 npm audit covers no packages.
    - Low: L1–L9. Info: I1–I5.
    - Merged with the findings of gates 25 and 26 into fix tasks F1 and later.
  - Give the reviewer the changed files, requirements.md, the relevant design sections and this task list.
  - _Requirements: all_
  - _Owner: review_
  - _Files: none_
  - _Depends: 22_
  - _Done when:_ no open finding of high severity or above; medium findings are fixed or accepted by the user.

- [x] 24. Security scope file
  - _Note: the user confirmed the scope on 2026-12-08._
  - Write `.kiro/steering/security.md`:
    - target: the local stack at http://localhost:8000 only;
    - allowed: scans, plus authorization and IDOR checks with test accounts;
    - exclusions;
    - stop conditions.
  - The user confirms it before task 25.
  - _Requirements: —_
  - _Owner: lead_
  - _Files: `.kiro/steering/security.md`_
  - _Depends: 22_
  - _Done when:_ the user has confirmed the scope in writing.

- [x] 25. Gate 3: security review and scans
  - _Result (2026-12-08): SECURITY REVIEW PASS. 0 critical, 0 high, 4 medium, 5 low, 6 info. Secrets scan: 48 false positives, 0 real. composer and npm audits: 0 vulnerabilities. Trivy: OS CVEs in the base image, mostly from the build toolchain. User decisions recorded (2.13, 10.11, NFR-12 addition, RR8, ADR-38, image refresh). Fixes are F1–F6._
  - **Scans:** secrets (detect-secrets), SAST (Semgrep), `composer audit`, `npm audit`, Dockerfile and compose checks, and a container image scan.
  - **From task 9:** the `pool_change_logs_no_replace` trigger matches on `id`. A raw insert with an explicit id such as -1 would need direct database access. Note it as residual, or confirm it is not reachable.
  - **From task 2:** the image scan must cover the PHP base's build toolchain (gcc and friends), which stays in the runtime image. Report whether purging it is worth the effort.
  - **Review:** verify the TH01–TH31 mitigations and the privacy findings P1–P8, with authorized local checks per security.md.
  - _Requirements: all security criteria (1.x, 2.x, 4.x, 6.x, 7.x, 10.x, NFR-1 to NFR-5, NFR-10 to NFR-12)_
  - _Owner: security_
  - _Files: none (findings become fix tasks for the code owner)_
  - _Depends: 22; runs in parallel with 23 and 26 (24 done)_
  - _Approval: approved by the user on 2026-12-08:_
    - _pinned `uvx` scanners (detect-secrets, semgrep with its registry rules, checkov, zizmor);_
    - _`composer audit` and `npm audit`;_
    - _a pinned Trivy image with its vulnerability database._
  - _Done when:_ no open high or critical finding; the secrets scan is clean; the dependency audit has been reviewed.

- [x] 26. Gate 4: UI review
  - _Result (2026-12-08): FIX FIRST._
    - Lighthouse accessibility is 100 on every page audited.
    - One blocker: the pool URL example in the label stops reflow at 320 px, and at 360 px with an error (WCAG 1.4.10).
    - Everything else is low or a suggestion.
    - Fixes go in F7. After F7, task 26 is rerun on the changed pages.
  - The lead runs `frontend-designer:ui-reviewer` on the running stack, including a Lighthouse accessibility audit and the keyboard checklist.
  - _Requirements: NFR-6, NFR-10_
  - _Owner: lead_
  - _Files: none_
  - _Depends: 22; runs in parallel with 23 and 25_
  - _Done when:_ the verdict is "ship" and the accessibility findings are fixed.

- [x] 27. Gate 5: spec sync and residual-risk decisions
  - _Done (2026-12-08):_
    - Requirements now have 96 IDs, including 2.13 and 10.11 added in verification, each with tests (CriteriaCoverageTest).
    - The design records ADR-37 and ADR-38 and the accepted risks RR1–RR8. RR8 covers the base-image CVEs with no fix.
    - Gates 1–4 have passed; gates 2–4 passed after the fixes in F1–F7.
    - The steering limiter list is updated.
    - Known drift that is documented, not blocking: some design traceability rows name test files that were later split or renamed. The authoritative mapping is the `req-` groups in the suite (CriteriaCoverageTest, `--list-groups`).
  - Check that requirements, design and tasks match what was built.
  - The user accepts or rejects each of RR1–RR7. Accepted risks are recorded in design.md "Accepted risks" and in `spec.json` `accepted_risks`.
  - _Requirements: —_
  - _Owner: lead_
  - _Files: `.kiro/specs/miner-management/*`_
  - _Depends: F7_
  - _Done when:_ every RR has a recorded decision, and the spec matches the code.

## Group 5b: Fixes from gates 2, 3 and 4 (2026-12-08)
_User decision (2026-12-08, faster mode for the remaining work):_
- _Fixes for one owner go to the same agent session, continued rather than restarted (backend: F1, then F2, then F6; frontend: F7 goes to the 16a/16b agent)._
- _No mutation runs and no extra data sets; one or two focused tests per behaviour._
- _During a task, run only the related tests; run the full suite and Pint once at the end._
- _Briefs quote the relevant design text instead of asking agents to read all of design.md._
- _The UI re-review covers only the changed pages (miners/show, miners/create) and has a time cap._
One writer at a time. Every fix keeps the suite and Pint green. A changed behaviour gets a test.

- [x] F1. Unused Fortify JSON routes, password confirmation limiter, longer TOTP secret
  - _Note: done 2026-12-08. Fortify::ignoreRoutes() is used and the 13 routes the app needs are re-declared, leaving 24 routes. The secret is 32 characters. The new events are auth.password_confirm_failed and auth.password_confirm_locked_out. tests/criteria.txt has 96 IDs._
  - **2.13 and L5:** remove (or answer 404 for) `two-factor.qr-code`, `two-factor.secret-key`, `two-factor.recovery-codes` and `password.confirmation`. Prefer unregistering them; the UI renders everything on the server. Update the pinned route list in tests/Feature/Security/RouteInventoryTest.php and the related assertions.
  - **10.11 and M1:** a `password-confirm` limiter (5 per minute per user ID) on `password.confirm.store`. Its `response()` logs a lockout. Each wrong password is logged as a new SecurityLog event `auth.password_confirm_failed` (user ID only).
  - **S-L2:** set `secret-length` to 32 in the Fortify 2FA feature options (160 bits).
  - _Requirements: 2.13, 10.8, 10.11, 2.11, NFR-11_
  - _Owner: backend_
  - _Files: `app/Providers/**`, `config/fortify.php`, `routes/web.php`, `bootstrap/app.php`, `app/Http/Middleware/**` (new file only), `app/Support/SecurityLog.php` (the new event), `app/Listeners/LogAuthenticationEvents.php`, `tests/Feature/Security/RouteInventoryTest.php`, `tests/Feature/TwoFactorSmoke/**`, `tests/Feature/AuthSmoke/**`_
  - _Depends: 26_
  - _Done when:_
    - The suite and Pint pass.
    - Tests show: the 4 routes are gone or return 404 with 2FA on; the 6th confirmation in a minute gets 429 without checking the password; each wrong password writes one log line.

- [x] F2. 2FA hourly cap, upload 429 log, audit trigger, damaged-image message
  - _Note: done 2026-12-08. 1297 tests pass and the README has 99 links, 0 broken. Changes: the 2fa-hour limit has an `after` callback (counts only attempts that end with nobody signed in); the ReadableImageHeader rule; migration 000004 fixes the trigger. ProfilePictureStorageTest:255 was updated for the upload-lockout log._
  - **M2 (10.4):** the `2fa-hour` limit counts only failed challenges (an `after` callback). Correct codes do not use it up.
  - **S-L4 / L2:** the `profile-picture` limiter's `response()` logs `upload.rejected` with reason `too_many_attempts`.
  - **S-L3:** a new migration recreates `pool_change_logs_no_replace` with `WHEN NEW.id > 0 AND EXISTS(...)`, so a forged id ≤ 0 row cannot block the auto-id inserts.
  - **L3:** a file whose signature passes `mimes` but has no readable image header gets the image-type message and reason, not the dimensions one.
  - _Requirements: 10.4, 10.6, NFR-5, 6.4, 6.2, 7.3_
  - _Owner: backend_
  - _Files: `app/Providers/AppServiceProvider.php`, `app/Http/Requests/UpdateProfilePictureRequest.php`, `app/Rules/**`, `database/migrations/*_fix_pool_change_logs_no_replace_trigger.php` (new), `tests/Feature/TwoFactorSmoke/**`, `tests/Feature/ProfileSmoke/**`, `tests/Feature/MinersSmoke/AuditLogAppendOnlyTest.php`_
  - _Depends: F1_
  - _Done when:_
    - The suite and Pint pass.
    - Tests show: 15 invalid codes plus 6 successes in an hour do not lock the account; an upload 429 is logged; inserting id −1 no longer blocks later pool changes.

- [x] F3. Images, nginx and repository hygiene
  - _Note: done 2026-12-08. Only the composer digest changed. The runtime image has no gcc, make, composer or curl, and no tests/. nginx's own pages send a CSP; an unknown Host gets 444; 502/503/504 get the security headers. `.npmrc` has min-release-age=7. Six README anchors moved; F6 fixes them, and F6 runs before F4 and F5._
  - **S-M3:** refresh the 4 base image digests (approved 2026-12-08). Purge `$PHPIZE_DEPS` after the extension build. Keep Composer out of the app stage. Copy `tests/` and `phpunit.xml` into the test stage only (L7).
  - **L1:** nginx-generated pages carry a CSP; `@app` gateway errors (502, 504) also get the NFR-2 headers.
  - **S-L1:** `server_name localhost 127.0.0.1` plus a default server that returns 444.
  - **L6:** composer.json drops the stale `allow-plugins` entries (pest, php-http/discovery) and the `post-create-project-cmd` scripts.
  - **S-M4 and ADR-38:** `.npmrc` gets `min-release-age=7`; the composer stage `FROM` carries a literal digest.
  - _Requirements: NFR-12, NFR-2, NFR-10, 7.7_
  - _Owner: devops_
  - _Files: `Dockerfile`, `docker/**`, `docker-compose.yml`, `.dockerignore`, `composer.json` (config and scripts only, then `composer validate`), `.npmrc`_
  - _Depends: F2, and the UI review finished (the stack is restarted here)_
  - _Approval: pulling refreshed digests of the 4 approved images (2026-12-08); rebuilding and restarting this project's stack on 8001._
  - _Done when:_
    - `docker compose run --rm --build test` passes.
    - `APP_PORT=8001 docker compose up --build --wait` is healthy.
    - `command -v gcc make composer` finds nothing in the app container.
    - nginx 404 pages carry a CSP.
    - `curl -H "Host: evil.example.com"` gets no response (444).

- [x] F4. CI workflows
  - _Note: done 2026-12-08. detect-secrets: 50 findings, all 50 allowed. Lead decision: the 2 new SecurityLog event-name constants are false positives of the approved config-key kind. zizmor low: clean. checkov Dockerfile: 0 failed. npm audit includes dev packages; the image refs are read from the literal FROM lines. The smoke job asserts the compose hardening, the 444 reply and the CSP on nginx 404s._
  - **S-M4 and ADR-38:** allow-list the 48 reviewed detect-secrets false positives by (file, type, hash), using the gate 3 scan output in the scratchpad (`scans/detect-secrets.json`). Run a full `npm audit --audit-level=high` (dev packages included). Set zizmor to `--min-severity low`.
  - **M3:** in the smoke job, assert the app environment (APP_DEBUG false, CACHE_STORE database, SESSION_DRIVER file, APP_KEY_FILE set), `read_only`, `cap_drop` ALL and no `privileged`.
  - _Requirements: NFR-12, 10.1_
  - _Owner: cicd_
  - _Files: `.github/workflows/**`_
  - _Depends: F3_
  - _Done when:_
    - The YAML parses and zizmor is clean.
    - The detect-secrets filter run locally against the new tree reports 0 unallowed findings.

- [x] F5. Tests for the new criteria and test hygiene
  - _Note: done 2026-12-08. 1302 tests pass; CriteriaCoverageTest is green at 96 IDs. DockerfileTest (6 tests, req-nfr12 and req-10.1) added; ExampleTest deleted; PageLoadTest needed no change._
  - ~~Traceability tests for 2.13 and 10.11, and both IDs in tests/criteria.txt~~ (done in F1/F2).
  - **M3:** an in-suite check of the Dockerfile:
    - every image ARG is pinned with `@sha256:`;
    - the app and test stages run as `USER app`;
    - the app stage has no Composer or toolchain;
    - the lockfiles exist.
  - **L9:** delete `tests/Unit/ExampleTest.php`.
  - **I2:** keep NFR-7 timing but give it a CI-safe margin or a separate group; report which.
  - _Requirements: 2.13, 10.11, 8.4, NFR-12, 10.1_
  - _Owner: test_
  - _Files: `tests/**`_
  - _Depends: F4_
  - _Done when:_ the suite passes with CriteriaCoverageTest green at 96 IDs.

- [x] F6. README and comment sweep
  - _Note: done 2026-12-08. 1297 tests pass; README has 104 links, 0 bad. Notifiable and resources/js/app.js were removed; the session fallback is now `file`._
  - **README:**
    - L4: the per-IP limit is shared locally;
    - gate 1: four FPM NOTICE lines; nginx buffering only for large uploads;
    - test counts;
    - RR8;
    - the new protections: 2.13, 10.11, the toolchain-free image, Host header pinning.
  - **L8:** fix the stale comments in SecurityLog.php, PlainText.php, MinerPolicy.php, auth/login.blade.php and User.php. Remove the unused `resources/js/app.js` input if nothing loads it, and the skeleton `inspire` command.
  - **I4:** session config default (document it, or set the fallback to file).
  - Rerun the README link check.
  - _Requirements: 9.1–9.4_
  - _Owner: backend_
  - _Files: `README.md`, the listed source files (comments only), `vite.config.js`, `routes/console.php`, `config/session.php` (default only)_
  - _Depends: F5_
  - _Done when:_ the suite and Pint pass, and the README link check reports 0 broken links and 0 bad anchors.

- [x] F7. UI review fixes
  - _Note (2026-12-08):_
    - 1302 tests pass.
    - Blocker: fixed by wrapping the label text and a `minmax(0,1fr)` grid column. The example stays in the label, because ChangePoolUrlTest:146 pins it and several tests pin `aria-describedby` to exactly `<field>-error`.
    - Done: novalidate, table alignment and wrapping, details marker, user-name wrapping, error-summary position, 404 next step.
    - Lead decision: findings 8, 9 and 11 (message texts, role=alert, aria-disabled) stay as they are. They are low and pinned by tests.
    - The stack was rebuilt on 8001 for the limited re-review.
  - _Re-review (task 26, 2026-12-08): verdict SHIP. /miners/{id} and /miners/create reflow at 320 and 360 px (scrollWidth = viewport, with and without errors); all 7 spot checks pass; no WCAG AA failure remains._
  - **Blocker (1.4.10):** move the pool URL example out of the `<label>` into a hint linked with `aria-describedby` (miners/show and miners/create). Give the grid in miners/show `grid-cols-[minmax(0,1fr)]` below lg. Add `overflow-wrap: anywhere` for labels as a safety net. Result: no sideways scroll at 320 and 360 px, with and without errors.
  - **Medium:** add `novalidate` to every form, so empty fields reach the server-side error summary.
  - **Low:**
    - in `.data-table`, align `tbody th` to start, and use `overflow-wrap: break-word` with no splitting of IP addresses;
    - give the recovery-code `<details>` an open/closed marker and a neutral label;
    - let the user name wrap below md;
    - put the 2FA challenge error summary after the intro paragraph;
    - make the 404 page offer a next step;
    - drop `role=alert` from the error summary (it already takes focus);
    - remove `aria-disabled` from the pagination spans.
  - **Messages:** override the unhelpful default messages for an invalid 2FA code, a mismatched confirmation and failed sign-in with actionable text that keeps 1.6's identical message. Use the existing lang files, or add `lang/en` overrides.
  - _Requirements: NFR-6, 3.8, 2.1_
  - _Owner: frontend_
  - _Files: `resources/css/app.css`, `resources/views/**`, `lang/**` (new overrides only)_
  - _Depends: F6_
  - _Done when:_
    - The suite passes.
    - The UI reviewer reruns the changed pages: no sideways scroll at 320 and 360 px on /miners/{id} and /miners/create, with errors, and the verdict is "ship".

## Group 6: Release (Phase 6, only on the user's request; each step needs its own yes)

- [x] 28. Security gate (gate mode) on the exact tree to be committed
  - _Result 2026-12-08: SECURITY GATE PASS. Code state sha256 9e81da28… (268 files). Open: 1 low (G-L1). No new risks need acceptance. Any change to the tree before the commit means rerunning this gate._
  - Record the result in `spec.json` → `security_gate`.
  - _Owner: security_
  - _Files: none_
  - _Depends: 27_
  - _Done when:_ the result is `pass`, with every risk that needs acceptance accepted by the user.
- [x] 29. `git init` and the first commit
  - _Note (2026-12-08): commit f4be781 on `main`, 268 files (the same list as the gate manifest). The extra secret scan of the two spec files changed after the gate found nothing. No `.env`, `*.sqlite` or key file is tracked._
  - Run a secret scan of the staged files first. Check that `.gitattributes` is present and that no `.env`, `*.sqlite` or key file is staged.
  - _Owner: lead_
  - _Files: none_
  - _Depends: 28_
  - _Approval: `git init` and the commit message, each asked separately._
  - _Done when:_ `git status` is clean, and `git ls-files` contains no `.env`, `*.sqlite` or `*.key` file.
- [x] 30. Clean-checkout run
  - _Note (2026-12-08): a fresh clone of f4be781 (no `.env`, no `vendor`) ran `docker compose up --build --wait` (healthy in 19 s, `/up` 200, `/login` 200, key and database created) and `docker compose run --rm --build test` (1302 passed, 50 s). Compose project `minerclean` on port 8002, removed afterwards._
  - Clone the local repository into a temporary folder and run the README's start and test commands verbatim.
  - _Requirements: 8.5, 9.1, NFR-8_
  - _Owner: test_
  - _Files: none_
  - _Depends: 29_
  - _Done when:_ both commands succeed and `/up` returns 200 from the clone.
- [x] 31. Publish to GitHub
  - _Note (2026-12-08): public repository https://github.com/a-eslami/miner-management created; `main` pushed. The README clone URL is filled in. The owner settings below are for the repository owner to apply in GitHub._
  - Create the public GitHub repository and push.
  - _Owner: lead_
  - _Files: none_
  - _Depends: 30, and a passed security gate for that exact commit_
  - _Approval: creating the public repository and the push, each asked separately._
  - **After the push (owner's settings, from task 21):**
    - a ruleset on `main` requiring the checks test, smoke and security-gate (and lint), added after the first green run;
    - a CODEOWNERS entry for `/.github/`;
    - Actions default permission set to read-only;
    - approval required before workflows run for fork pull requests.
  - _Done when:_ the repository URL is reported and the pushed commit matches the gated commit.
