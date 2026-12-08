# Structure

Layout as built (refreshed 2026-12-08, task 20).

## Layout
- `app/Http/Controllers/`: thin controllers: MinerController, MinerPoolUrlController, ProfileController, ProfilePictureController, TwoFactorSettingsController.
- `app/Http/Requests/`: Form Requests holding validation rules.
- `app/Policies/`: MinerPolicy and UserPolicy (owner only; `denyAsNotFound`).
- `app/Rules/`: StratumPoolUrl, PlainText, NotCommonPassword, NotPhpFileName.
- `app/Actions/`: ChangeMinerPoolUrl (pool change and audit entry in one transaction), StoreProfilePicture, PoolUrlChangeResult; `app/Actions/Fortify/` holds CreateNewUser, PasswordValidationRules and ConfirmTwoFactorAuthentication (which logs wrong setup codes).
- `app/Models/`: User, Miner, PoolChangeLog (append-only).
- `database/migrations/`, `database/factories/`, `database/seeders/`: schema and test data.
- `resources/views/`: Blade views.
- `routes/web.php`: web routes, grouped behind `auth` middleware.
- `storage/app/private/`: uploaded profile pictures (never under `public/`).
- `tests/Feature/`: the traceability tests (Auth, TwoFactor, Miners, Audit, Profile, Security, Privacy, Accessibility, Performance, Meta) and the backend smoke tests (`*Smoke`, Baseline). `tests/Unit/` holds the rule and fixture tests. `tests/Support/` holds the shared harness, and `tests/criteria.txt` lists the requirement IDs the coverage test checks.
- `app/Support/`: PoolUrl parser, ImageSanitizer, SecurityLog, TOTP replay-guard provider.
- `app/Http/Middleware/`: SecurityHeaders, RequireCsrfToken, IgnoreRememberMe, and StartSession, which keeps non-page routes such as `profile-pictures.show` out of `_previous.url`. Add any future file-serving web route to `StartSession::NOT_A_PAGE`.
- `app/Listeners/`: authentication event logging.
- `app/Actions/Fortify/`: Fortify actions (CreateNewUser, PasswordValidationRules).
- `resources/security/`: bundled common-password list and its licence notice.
- `Dockerfile` (multi-stage: php-base, vendor, assets, app, test, web), `docker-compose.yml` (reviewer path), `docker-compose.dev.yml` (explicit dev overlay), `docker/nginx/`, `docker/php/`, `docker/entrypoint.sh`: container setup.
- `README.md`: run instructions and the security explanations reviewers read.

## Boundaries
- Controllers call Form Requests (validation), Policies (authorization) and Actions (side effects); business logic does not live in controllers or views.
- Every miner query for a user goes through ownership checks; no route reads or writes a miner without authorization.
- Uploaded files are only read back through an authenticated application route, never served directly by the web server from their storage path.

## Adding things
- New page: route in `routes/web.php`, controller method, Form Request if it takes input, Blade view, feature test.
- New migration: `php artisan make:migration` (run in the container), with a matching factory update.
- New rate limit: named limiter in the service provider, applied with `throttle:<name>` middleware, plus a test for the 429 response.
