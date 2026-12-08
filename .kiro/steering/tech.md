# Technology

Versions are confirmed from `composer.lock` and `package-lock.json` (refreshed 2026-12-08, task 20); those files stay the source of truth. Decisions are ADR-1 to ADR-36 in `.kiro/specs/miner-management/design.md`.

## Locked versions (2026-12-08)
- PHP 8.4.28 (`php:8.4.28-fpm-trixie`); Composer 2.11.3; Node 24.23.0 (build stage only); nginx-unprivileged 1.30.8. All base images are pinned by digest in the `Dockerfile`.
- laravel/framework v13.45.0; laravel/fortify v1.44.0, which pulls in pragmarx/google2fa v9.1.0, bacon/bacon-qr-code v3.1.1 and laravel/passkeys v0.3.0 (unused).
- phpunit/phpunit 12.5.47; laravel/pint v1.32.3.
- vite 8.4.1; tailwindcss and @tailwindcss/vite 4.3.5; laravel-vite-plugin 3.2.1.
- `composer.json` pins `config.platform.php` to 8.4.28.

## Stack
- Runtime: PHP 8.4, FPM and CLI, in Docker. Laravel 13 supports PHP 8.3–8.5. The host has no PHP or Composer.
- Backend: Laravel 13.x, the current stable major (released 2026-03-17). The exact minor version is pinned by `composer.lock`.
- Authentication: Laravel Fortify 1.44 (headless), with Blade views we write ourselves. No starter kit (ADR-2). Only registration and TOTP 2FA are enabled (ADR-29). Fortify pulls in pragmarx/google2fa and bacon/bacon-qr-code.
- TOTP replay: a custom provider records the matched time step (ADR-30).
- Passwords: Argon2id (ADR-34), at least 12 characters, and a bundled common-password list (ADR-35).
- Frontend: server-rendered Blade with Tailwind CSS, built by Vite in a Node 24 Docker build stage (ADR-4). No Livewire or Inertia.
- Data: SQLite on the data volume; in-memory SQLite for tests. Sessions use the `file` driver; cache and rate limiter use the `database` store (ADR-15).
- Images: PHP GD with JPEG, PNG and WebP. Every upload is re-encoded to WebP, at most 512 px (ADR-6, ADR-7).
- Infrastructure: Docker Compose with three services:
  - `web`: nginx-unprivileged, runs only `public/index.php`.
  - `app`: php-fpm, non-root, internal network.
  - `test`: runs the suite with no network and no data volume.

  State lives in one named volume at `storage/`. Details are in design.md, "Deployment and operations".
- CI/CD: GitHub Actions (task 21): Pint, tests, smoke checks and the required `security-gate` job. Files are only validated locally; nothing runs until the user pushes.
- Source control: Git, delivered as a public GitHub repository. The repository does not exist yet. `git init`, each commit, creating the GitHub repository and each push need the user's explicit approval.

## Commands (as built; task 22 runs each once on the running stack)
- Start (reviewer): `docker compose up --build --wait`, then http://localhost:8000
- Test: `docker compose run --rm --build test` (about 1285 tests, about 50 s). One requirement: `docker compose run --rm test php artisan test --group=req-8.1`
- Seed demo data (after the first `up`): `docker compose run --rm app php artisan db:seed --class=DemoSeeder --force`
- Lint/format: `docker compose run --rm test vendor/bin/pint --test`
- Artisan: `docker compose run --rm app php artisan <command>`
- Logs, including security events: `docker compose logs -f app`
- Reset all data: `docker compose down -v`
- Dev overlay (Windows PowerShell): `$env:COMPOSE_FILE = "docker-compose.yml;docker-compose.dev.yml"`
- Never run in containers: `key:generate`, `config:cache`, `storage:link`

## Conventions
- Validation lives in Form Request classes.
- Authorization lives in Policies. Another user's resource returns 404 through `denyAsNotFound()`, with a uniform 404 renderer.
- Actions with side effects (pool change plus audit entry, picture store) are single-purpose Action classes run inside a database transaction.
- Owner IDs come from the authenticated user, never from request input. Models declare their fillable attributes (Laravel 13 `#[Fillable([...])]` attribute, or `$fillable`).
- Blade uses `{{ }}` escaping only; never `{!! !!}`.
- Rate limiters are named and defined in AppServiceProvider: `login`, `two-factor`, `pool-change`, `profile-picture`, `password-confirm`. Each stacked limit has its own key prefix.
- Security headers are set in the SecurityHeaders middleware. CSRF tokens are always required (RequireCsrfToken).
- Logging: stderr in the container. Security events go to the `security` channel as JSON, with IDs and reason codes only. Never log passwords, codes, secrets, session IDs, file contents or the email of an unknown account.
- Tests: PHPUnit 12. Feature tests go in `tests/Feature/<Area>`, unit tests in `tests/Unit`. Methods are named `test_<criterion>_<behaviour>` and tagged `#[Group('req-<id>')]`. Upload fixtures are generated at test time; no binary fixtures are committed.
- Formatting: Laravel Pint defaults.

## Constraints
- Host tools: Docker 29 (Linux engine), Node 24, Git 2.52. No PHP, Composer or database server on the host.
- Approved by the user on 2026-12-07:
  - pulling the PHP and Composer Docker images;
  - installing the project's Composer and npm packages;
  - downloading the SecLists common-password list (MIT) into the repository; on 2026-12-08 the top-1,000,000 list, filtered to entries of 12 or more characters.
  - on 2026-12-08, for the security gate (task 25):
    - pinned scanners through `uvx` (detect-secrets, semgrep, checkov, zizmor), plus semgrep registry rules;
    - `composer audit` and `npm audit` network queries;
    - a pinned Trivy image with its vulnerability database.
- Approved by the user on 2026-12-08: pulling `node:24-trixie-slim` and `nginx/nginx-unprivileged:1.30-alpine`.
- Prefer first-party Laravel packages. Every third-party package is listed in design.md with its reason.
- The app makes no outbound network calls.
- Supported browsers: current Chrome, Edge, Firefox and Safari.
