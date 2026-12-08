# Design: Miner management (Part 1 build)

> Status: draft for approval, 2026-12-07. Merged by the lead from four consults: architect (design), security-engineer (threat model and privacy), test (strategy) and devops (plan). Where the consults disagreed, the choice and its reason are recorded as an ADR (ADR-18 to ADR-33). Labels: (verify), (inferred), [V], [VS], [fetched] and [memory] mark claims to check during implementation. Requirement 10, NFR-10 to NFR-12 and the amendments to 2.11, 4.8, 7.4, 8.4, NFR-1 and NFR-7 were re-approved by the user on 2026-12-07 (all four groups) and are designed in (ADR-34, ADR-35 and the component rows for them).

## Overview
This design implements [requirements.md](./requirements.md), approved 2026-12-07: Requirements 1–9 and NFR-1–NFR-9. It is a server-rendered Laravel 13 app.
- **Authentication:** Laravel Fortify provides sign-in, registration and opt-in TOTP 2FA. All views are hand-written Blade.
- **Miners:** a signed-in owner adds miners and changes a miner's pool URL. Each change passes a fixed gate order: CSRF, auth, a per-user rate limit, an ownership policy (404 for others), then a strict stratum URL parser. An Action then writes the change and an append-only audit row in one transaction.
- **Profile pictures:** decoded by content and re-encoded to WebP with GD. Stored under a random name on a private disk and served only through an authenticated controller.
- **Runtime:** Docker only. nginx runs nothing but `public/index.php`.

## Steering alignment
- **Stack:**
  - Laravel 13.x and PHP 8.4, which tech.md leaves open. Fortify without a starter kit (ADR-2).
  - GD only, no Imagick or Intervention (ADR-6).
  - PHPUnit, the skeleton default.
  - Sessions on the **file** driver and cache/rate limiter on the **database** driver (tech.md allows either; NFR-4, see ADR-15).
- **Conventions kept:** Form Requests for validation, Policies for authorization, single-purpose Actions inside transactions, `$fillable` everywhere, owner IDs taken from the session only, Blade `{{ }}` only. The QR code is rendered as `<img src="data:image/svg+xml;base64,{{ base64_encode(...) }}">`, so no `{!! !!}` exception is needed.
- **Rate limiters in one place:** Fortify's `login` and `two-factor` limiters move from FortifyServiceProvider into `AppServiceProvider::configureRateLimiting()`, next to `pool-change`.
- **Additions to structure.md:**
  - `app/Support/` holds PoolUrl, ImageSanitizer and SecurityLog.
  - `app/Http/Middleware/` holds SecurityHeaders and RequireCsrfToken.
  - `app/Exceptions/` holds the domain exceptions.
  - `app/Actions/Fortify/` follows Fortify's convention.
  - Pictures live in `storage/app/private/profile-pictures` (dedicated disk).
- **Commands:**
  - `npm ci && npm run build` runs in a Node 24 **Docker build stage**, not on the host (NFR-8).
  - Test: `docker compose run --rm --build test` (separate `test` service, ADR-19).
  - Lint: `docker compose run --rm test vendor/bin/pint --test`.

## Architecture

### Components
```mermaid
flowchart LR
  subgraph APP["Laravel 13 app in php-fpm"]
    GM["Global middleware<br/>SecurityHeaders (prepended), TrustProxies (none trusted),<br/>ValidatePostSize, TrimStrings (except pool_url, worker_name)"]
    WG["web group<br/>StartSession, RequireCsrfToken (token always)"]
    FT["Fortify routes<br/>login, register, logout, 2FA challenge,<br/>2FA management, password confirm"]
    RM["Route middleware, sorted<br/>auth, throttle, bindings, can"]
    MC["MinerController<br/>MinerPoolUrlController"]
    PC["ProfileController, ProfilePictureController,<br/>TwoFactorSettingsController"]
    POL["MinerPolicy, UserPolicy<br/>denyAsNotFound"]
    LIM["Named limiters<br/>login, two-factor, pool-change"]
    FR["Form Requests<br/>StratumPoolUrl rule, PoolUrl"]
    CPA["ChangeMinerPoolUrl action"]
    SPA["StoreProfilePicture action"]
    IMG["ImageSanitizer (GD)"]
    SL["SecurityLog"]
    GM --> WG
    WG --> FT
    WG --> RM
    RM --> MC
    RM --> PC
    RM -.-> POL
    RM -.-> LIM
    MC --> FR
    PC --> FR
    MC --> CPA
    PC --> SPA
    SPA --> IMG
    POL -.-> SL
    LIM -.-> SL
    FR -.-> SL
    SPA -.-> SL
  end
  BR["Browser"] -->|"HTTP :8000"| NG["nginx<br/>root public/, only index.php runs,<br/>any other .php returns 404"]
  NG -->|"FastCGI, REMOTE_ADDR is the TCP peer"| GM
  FT --> DB[("SQLite<br/>users, miners, pool_change_logs, cache")]
  MC --> DB
  CPA --> DB
  SPA --> DSK[("storage/app/private/profile-pictures<br/>disk profile_pictures, serve off")]
  PC --> DSK
  WG -.-> SES[("storage/framework/sessions<br/>file driver")]
  SL --> LOG["stderr, JSON lines"]
```

### Sequence: sign-in with 2FA challenge
```mermaid
sequenceDiagram
  autonumber
  actor U as User
  participant B as Browser
  participant TL as throttle login
  participant AS as Fortify AuthenticatedSessionController
  participant R as RedirectIfTwoFactorAuthenticatable
  participant S as Session (file)
  participant T2 as throttle two-factor
  participant TC as Fortify TwoFactorAuthenticatedSessionController
  participant P as TwoFactorAuthenticationProvider
  participant C as Cache (database store)
  U->>B: email and password
  B->>TL: POST /login with CSRF token
  alt 6th attempt in 1 min for lower(email) and IP
    TL-->>B: 429, password not checked
  else allowed
    TL->>AS: hit counted, continue
    AS->>R: login pipeline
    alt unknown email or wrong password
      R-->>B: 302 back, same auth.failed message
    else user has confirmed 2FA
      R->>S: put login.id and login.remember, user NOT signed in
      R-->>B: 302 /two-factor-challenge
    end
  end
  U->>B: TOTP code or recovery code
  B->>T2: POST /two-factor-challenge
  alt 6th attempt in 1 min for this login.id
    T2-->>B: 429
  else allowed
    T2->>TC: continue
    TC->>S: read login.id
    alt recovery code given
      TC->>TC: hash_equals against decrypted codes, replace the used code
    else TOTP code given
      TC->>P: verify(decrypted secret, code)
      P->>C: get last accepted time step for HMAC(secret)
      P->>P: find the time step the code matches (window 1)
      P->>C: put the matched step for 300 s when it is newer
      P-->>TC: valid only if the matched step is newer than the last accepted one (ADR-30)
    end
    alt no valid code
      TC-->>B: 302 /two-factor-challenge with error
    else valid
      TC->>S: forget login.id, log in, regenerate session id
      TC-->>B: 302 /miners
    end
  end
```

### Sequence: pool change
```mermaid
sequenceDiagram
  autonumber
  actor U as Owner
  participant B as Browser
  participant CS as RequireCsrfToken
  participant AU as auth
  participant TH as throttle pool-change
  participant BI as SubstituteBindings
  participant PO as MinerPolicy via can
  participant FR as UpdateMinerPoolUrlRequest
  participant AC as ChangeMinerPoolUrl
  participant DB as SQLite
  participant SL as SecurityLog
  U->>B: new pool URL
  B->>CS: PATCH /miners/ID/pool-url with _token
  Note over CS,FR: Every rejecting branch returns at once. No miner or audit write happens before the Action.
  alt token missing or wrong
    CS-->>B: 419 if signed in, else 302 /login
  end
  CS->>AU: continue
  alt not signed in
    AU-->>B: 302 /login
  end
  AU->>TH: user ID known
  alt 6th request in 1 min for this user
    TH->>SL: pool_change.rate_limited
    TH-->>B: 429 with Retry-After
  end
  TH->>BI: hit counted, then resolve miner
  alt no miner with that ID
    BI-->>B: uniform 404
  end
  BI->>PO: authorize update
  alt miner owned by another user
    PO->>SL: miner.access_denied
    PO-->>B: uniform 404
  end
  PO->>FR: validate pool_url only
  alt invalid pool URL
    FR-->>B: 302 back with field error
  end
  FR->>AC: user, miner, canonical PoolUrl, request IP
  AC->>DB: BEGIN, read current pool_url
  alt same canonical URL
    AC->>DB: end transaction, nothing written
    AC-->>B: 302 miner page, unchanged message
  else different
    AC->>DB: UPDATE miners SET pool_url WHERE id and pool_url = old
    AC->>DB: INSERT pool_change_logs row
    AC->>DB: COMMIT, any failure rolls back both
    AC-->>B: 302 miner page, changed message
  end
```

### Sequence: profile picture upload
```mermaid
sequenceDiagram
  autonumber
  actor U as User
  participant B as Browser
  participant NG as nginx
  participant FR as UpdateProfilePictureRequest
  participant AC as StoreProfilePicture
  participant IS as ImageSanitizer GD
  participant DK as profile_pictures disk
  participant DB as SQLite
  participant SL as SecurityLog
  U->>B: choose file
  B->>NG: POST /profile-pictures multipart with _token
  alt body over 12 MB
    NG-->>B: 413 from nginx (7.4 amendment, RR6)
  end
  NG->>FR: via php-fpm, CSRF and auth
  FR->>FR: required, file, max 2048 KB, mimes jpg jpeg png webp by content, dimensions up to 4000
  alt a rule fails
    FR->>SL: upload.rejected with failed rule names
    FR-->>B: 302 back with picture error, nothing stored
  end
  FR->>AC: user and uploaded file
  AC->>IS: sanitize temp file
  IS->>IS: getimagesize header only, type JPEG PNG or WebP, 1 to 4000 px
  IS->>IS: decode with the type-specific GD loader
  IS->>IS: check decoded size, copy onto new truecolor canvas, fit 512 px
  IS->>IS: imagewebp quality 80, no metadata, no original bytes
  alt any step fails
    IS-->>AC: ImageRejected
    AC->>SL: upload.rejected with reason
    AC-->>B: 302 back with picture error, nothing stored
  end
  IS-->>AC: WebP bytes
  AC->>DK: put random 40 character name .webp
  AC->>DB: set users.profile_picture_path to new name
  alt DB update fails
    AC->>DK: delete new file
  end
  AC->>DK: delete previous file if any
  AC-->>B: 302 /profile, picture updated
```

### Runtime and container contract
Details are in [Deployment and operations](#deployment-and-operations). What the app needs from the container:
- PHP 8.4, FPM and CLI.
- Extensions: GD with JPEG, PNG and WebP (the build fails without them), pdo_sqlite and opcache. Not needed: exif, imagick, intl.
- php.ini values as in the Deployment section.
- `public/` is not writable by PHP.
- No HTTP proxy in front of nginx.

## Components and interfaces
| Component | Responsibility | Owner | Files |
|---|---|---|---|
| Fortify setup | Turn on `registration()` and `twoFactorAuthentication(confirm, confirmPassword)`; turn off the rest. Set `home=/miners`, `lowercase_usernames`, limiters `login` and `two-factor`. Register views and CreateNewUser. Delete the unused stubs (Reset/UpdateUserPassword, UpdateUserProfileInformation) and the published passkeys migration. | backend | config/fortify.php, app/Providers/FortifyServiceProvider.php, app/Actions/Fortify/{CreateNewUser,PasswordValidationRules}.php |
| Limiters and password policy | Named limiters `login` (5/min, lower(email)\|IP), `two-factor` (5/min, `login.id`) and `pool-change` (5/min, user ID, `response()` callback logs and returns 429). `Password::defaults(fn () => Password::min(12))`. | backend | app/Providers/AppServiceProvider.php |
| Added limits (10.4–10.6) | `login` returns two limits: 5/min per lower(email)\|IP and 20/min per IP (key prefix `login-ip:`). `two-factor` returns 5/min and 20/hour per `login.id` (prefixes `2fa-min:` and `2fa-hour:`). New `profile-picture` limiter: 10/min per user on `profile-pictures.store`. Each stacked limit has its own key prefix, so counters never merge. | backend | app/Providers/AppServiceProvider.php, routes/web.php |
| Common-password rule (10.9) | `NotCommonPassword` checks the lower-cased password against `resources/security/common-passwords.txt`. The list is SecLists `xato-net-10-million-passwords-1000000.txt` (MIT), filtered to the 46,146 entries of 12 or more characters; the licence notice is kept next to it. It is read from disk with no network call and added to PasswordValidationRules. | backend | app/Rules/NotCommonPassword.php, app/Actions/Fortify/PasswordValidationRules.php, resources/security/* |
| Name rule (10.10) | `PlainText` rejects Unicode control characters (category Cc) and bidi controls (U+061C, U+200E, U+200F, U+202A–U+202E, U+2066–U+2069) in user names and miner names | backend | app/Rules/PlainText.php |
| Authentication event log (NFR-11) | A listener on Laravel and Fortify auth events writes through SecurityLog: failed sign-in, failed 2FA code, recovery code used, 2FA enabled/confirmed/disabled, recovery codes regenerated. Lockouts are logged from the `login` and `two-factor` limiter `response()` callbacks, because Fortify's Lockout event does not fire when route throttling is used. Never logs the submitted email of an unknown account. A wrong code on the setup-confirmation form is logged by a container-bound subclass of Fortify's ConfirmTwoFactorAuthentication action (task 6a). | backend | app/Listeners/LogAuthenticationEvents.php, app/Providers/AppServiceProvider.php |
| TOTP replay guard | Custom `TwoFactorAuthenticationProvider` bound in AppServiceProvider (ADR-30). It wraps google2fa `verifyKeyNewer()`, stores the matched step per HMAC(secret) in `Cache::store('database')` for 300 s, and refuses same or earlier steps. | backend | app/Support/TotpReplayGuardProvider.php, app/Providers/AppServiceProvider.php |
| HTTP pipeline | Prepend SecurityHeaders globally. Replace PreventRequestForgery with RequireCsrfToken (`hasValidOrigin()` returns false). Exclude `pool_url` and `worker_name` from TrimStrings. `dontFlash` code and recovery_code. Render callbacks: a uniform 404, and a 419 on an `auth` route with no user becomes a 302 to `route('login')` (not `guest()`, to avoid a GET to a PATCH URL). | backend | bootstrap/app.php, app/Http/Middleware/{SecurityHeaders,RequireCsrfToken}.php |
| SecurityHeaders | Sets nosniff, `Referrer-Policy: strict-origin-when-cross-origin`, `X-Frame-Options: DENY` and a CSP (`default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'`). Never overwrites a header the controller already set. Adds `Cache-Control: no-store` to every response for a signed-in user (NFR-10). CSP is skipped when `app.debug` is on (dev only; the reviewer stack has debug off). | backend | app/Http/Middleware/SecurityHeaders.php |
| SecurityLog | Writes `miner.access_denied`, `pool_change.rate_limited` and `upload.rejected` with `{user_id, ip, route, method, reason, miner_id?}` to a `security` channel (Monolog JSON to stderr). | backend | app/Support/SecurityLog.php, config/logging.php |
| Models | `User`: TwoFactorAuthenticatable, `miners()`, hidden secrets, `password` cast to `hashed`. `Miner`: fillable name, ip_address, pool_url, worker_name; `pool_url` mutator canonicalises through PoolUrl. `PoolChangeLog`: `UPDATED_AT = null`, throws on `updating` and `deleting`. | backend | app/Models/*.php |
| Policies | `MinerPolicy::view/update`: allow the owner; otherwise `SecurityLog` then `Response::denyAsNotFound()`. `UserPolicy::viewProfilePicture`: allow only yourself, else denyAsNotFound. | backend | app/Policies/{MinerPolicy,UserPolicy}.php |
| PoolUrl and StratumPoolUrl | Parse, validate and canonicalise (rules below). The same rule is used on add and on change (5.6). | backend | app/Support/PoolUrl.php, app/Rules/StratumPoolUrl.php |
| Miners | index (scoped, paginate 25, empty state), create, store (`$request->user()->miners()->create($request->minerAttributes())`), show (history 25 per page, `history_page`) | backend | app/Http/Controllers/MinerController.php, app/Http/Requests/StoreMinerRequest.php |
| Pool change | Invokable controller. The Action does: transaction, read current, return Unchanged if equal, conditional `UPDATE … WHERE id=? AND pool_url=old` (0 rows throws PoolUrlChangedConcurrently), then INSERT audit. | backend | app/Http/Controllers/MinerPoolUrlController.php, app/Http/Requests/UpdateMinerPoolUrlRequest.php, app/Actions/ChangeMinerPoolUrl.php, app/Exceptions/PoolUrlChangedConcurrently.php |
| Audit log | Append-only table, model guards and SQLite triggers | backend | app/Models/PoolChangeLog.php, database/migrations/*_create_pool_change_logs_table.php |
| Profile picture | Form Request (layer 1, `failedValidation` logs), Action (store new, update DB, delete old), ImageSanitizer (sketch below), controller `show` with fixed headers, disk `profile_pictures` (root `storage/app/private/profile-pictures`, `serve` false, `throw` true). The `local` disk also gets `serve => false`. | backend | app/Http/Controllers/{ProfileController,ProfilePictureController}.php, app/Http/Requests/UpdateProfilePictureRequest.php, app/Actions/StoreProfilePicture.php, app/Support/ImageSanitizer.php, app/Exceptions/ImageRejected.php, config/filesystems.php |
| 2FA settings page | States: off (Enable button), pending (QR as data-URI `<img>` with alt text, secret key as text grouped by 4, confirm form), on (recovery codes in `<details>`, regenerate, disable). Sends `Cache-Control: no-store`. | backend + frontend | app/Http/Controllers/TwoFactorSettingsController.php, resources/views/settings/two-factor.blade.php |
| Views and components | App and guest layouts (nav with avatar and sign-out), form field component (label, `aria-describedby`, `aria-invalid`), error summary ("Error:" title prefix, links to fields, focused on load), status flash (`role="status"`), auth views, miner and profile views, error pages 404/419/429/500 | frontend | resources/views/**, resources/css/app.css |
| Seeders | Demo data plus PerformanceSeeder (100 miners × 100 audit rows) for NFR-7 | backend | database/seeders/*, database/factories/* |
| Container | Multi-stage Dockerfile (composer, node 24, php-fpm), nginx config, compose, php.ini, entrypoint | devops | Dockerfile, docker-compose.yml, docker/**, .dockerignore |
| Tests | Feature and unit tests, traceability to criterion IDs | test | tests/** |
| README | Run steps, 2FA, upload layers, ownership, pool rules, rate limit, audit, each with file links | backend (lead reviews) | README.md |

**PoolUrl rules** (checked on the raw, untrimmed string, first failure wins, each with its own message):
1. String of at most 255 bytes (5.5).
2. No whitespace or control characters: `/[\s\x00-\x1F\x7F]/u`. Invalid UTF-8 also fails (5.5).
3. Anchored pattern, case-insensitive: `~\A(stratum\+(?:tcp|ssl))://(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?):([0-9]{1,5})/?\z~i`. This rejects other schemes, `user:pass@`, paths other than `/`, `?` and `#` (5.1, 5.4).
4. Host (5.2; ADR-32):
   - `[…]` must pass `FILTER_VALIDATE_IP` with `FILTER_FLAG_IPV6` (no zone ID).
   - Digits and dots only must pass `FILTER_VALIDATE_IP` with `FILTER_FLAG_IPV4`. No leading zeros.
   - Anything else is a domain:
     - 2 or more labels of 1–63 ASCII letters, digits or hyphens, with no leading or trailing hyphen;
     - at most 253 characters in total;
     - the last label is alphabetic or `xn--` punycode;
     - no trailing dot.
   - Rejected: unbracketed IPv6, bracketed IPv4, Unicode hosts.
5. Port is 1–65535, written without a leading zero or a sign (5.3).
6. `->value` is the canonical form (A3).

Pool URLs are only ever shown as escaped text, never as `href`.

**ImageSanitizer sketch** (the "show in code" piece for the README):
```php
private const LOADERS = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_WEBP => 'imagecreatefromwebp'];
public function toWebp(string $path): string                    // throws ImageRejected
{
    $info = @getimagesize($path);                                  // header only: no pixel decode yet
    if ($info === false || ! isset(self::LOADERS[$info[2]])) throw ImageRejected::type();
    [$w, $h] = $info;
    if ($w < 1 || $h < 1 || $w > 4000 || $h > 4000) throw ImageRejected::dimensions();   // bounds decode memory
    try { $src = (self::LOADERS[$info[2]])($path); } catch (\ErrorException|\ValueError) { $src = false; }
    if (! $src instanceof \GdImage || imagesx($src) !== $w || imagesy($src) !== $h) throw ImageRejected::undecodable();
    $s = min(1, 512 / max($w, $h));
    $dst = imagecreatetruecolor(max(1, (int) round($w * $s)), max(1, (int) round($h * $s)));  // always a new truecolor canvas (palette PNG/WebP safe)
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
    ob_start(); $ok = imagewebp($dst, null, 80); $bytes = (string) ob_get_clean();   // lossy WebP: no EXIF, no original bytes
    if (! $ok || (getimagesizefromstring($bytes)[2] ?? null) !== IMAGETYPE_WEBP) throw ImageRejected::encode();
    return $bytes;
}
```

**Dependencies** (tech.md asks for every third-party package):

| Package | Kind | Reason |
|---|---|---|
| laravel/framework ^13 | first-party | framework |
| laravel/fortify ^1.44 | first-party | auth and TOTP 2FA backend |
| pragmarx/google2fa ^9 | third-party, via Fortify | TOTP |
| bacon/bacon-qr-code ^3 | third-party, via Fortify | QR SVG |
| laravel/passkeys ^0.3 | first-party, via Fortify, unused | hard requirement of Fortify; routes ignored (FortifyServiceProvider.php:123); feature off; migration deleted |
| laravel/tinker ^3 | first-party, skeleton `require` | REPL; kept as a skeleton default, not used by the app |
| web-auth/webauthn-lib 5.3 and its tree (cose-lib, spomky-labs/*, brick/math, symfony/serializer and friends) | third-party, via laravel/passkeys | not used; pulled in by Fortify's hard dependency; the feature and its routes are off (task 1 verified 0 passkey routes) |
| phpunit/phpunit ^12.5, laravel/pint, mockery, faker, collision, pail, pao | dev, skeleton defaults | tests and lint |
| vite, laravel-vite-plugin, tailwindcss, @tailwindcss/vite | npm, build stage only | CSS build; drop any unused skeleton JS packages (inferred) |

Rejected: intervention/image and intervention/gif (ADR-6); Livewire and Flux (ADR-2).

## API contracts
**Conventions**
- Every route is in the `web` group. Effective order: global middleware, then StartSession, then RequireCsrfToken, then `auth`, then `throttle`, then route-model binding, then `can`.
- Forms use POST, with `_method` for PATCH and DELETE.
- Success is a 302 with a flashed `status`.
- A validation failure is a 302 back with `$errors` and old input (minus `dontFlash`), or 422 JSON when `Accept: application/json`.
- A CSRF failure gives 419. A signed-out visitor on an `auth` route gets a 302 to `/login` instead.
- A signed-out visitor on an `auth` route without a CSRF problem also gets a 302 to `/login` (401 JSON).
- Every 404 is uniform: the same view, or `{"message":"Not found."}`, whether debug is on or off.
- A 429 carries `Retry-After` and `X-RateLimit-*` headers.

**Fortify routes** (v1.44.0, features as configured). Cells marked (verify) were not read from source.

| Route name | Method and path | Middleware | Fields and rules | Success | Errors |
|---|---|---|---|---|---|
| login | GET /login | guest | – | 200 | signed in: 302 /miners |
| login.store | POST /login | guest, throttle:login | email, password (required strings; email lowercased) | 302 /miners. A confirmed-2FA user gets 302 /two-factor-challenge and is not signed in. | 302 back with `email` error "These credentials do not match our records." (same for an unknown email); 429 on the 6th attempt per minute per lower(email)\|IP, including successful attempts; 419 |
| logout | POST /logout | auth (verify) | – | 302 / (session invalidated, token regenerated) | 419 |
| register | GET /register | guest | – | 200 | – |
| register.store | POST /register | guest | name required\|string\|max:255; email trimmed and lowercased, required\|email\|max:255\|unique:users,email; password required\|string\|min:12\|confirmed | 302 /miners, signed in | 302 back with errors; 419 |
| password.confirm | GET /user/confirm-password | auth | – | 200 | – |
| password.confirm.store | POST /user/confirm-password | auth | password | 302 to intended URL | 302 back with error (not throttled; see Security) |
| password.confirmation | GET /user/confirmed-password-status | auth | – | 200 JSON | – |
| two-factor.login | GET /two-factor-challenge | guest | – | 200 | no pending sign-in: 302 /login |
| two-factor.login.store | POST /two-factor-challenge | guest, throttle:two-factor | code or recovery_code (nullable strings) | 302 /miners; session regenerated; a used recovery code is replaced | 302 /two-factor-challenge with error; 429 on the 6th attempt per minute per `login.id`; 419 |
| two-factor.enable | POST /user/two-factor-authentication | auth, password.confirm | – | 302 back, status `two-factor-authentication-enabled` (secret created, not yet active) | not recently confirmed: 302 /user/confirm-password (JSON 423, verify) |
| two-factor.confirm | POST /user/confirmed-two-factor-authentication | auth, password.confirm | code required | 302 back, status `two-factor-authentication-confirmed` | 302 back with `code` error (named error bag, verify); 2FA stays off |
| two-factor.disable | DELETE /user/two-factor-authentication | auth, password.confirm | – | 302 back (status string: verify) | 302 /user/confirm-password |
| two-factor.qr-code / two-factor.secret-key / two-factor.recovery-codes | GET /user/two-factor-qr-code, /user/two-factor-secret-key, /user/two-factor-recovery-codes | auth, password.confirm | – | 200 JSON (registered by Fortify, not used by the UI) | as above |
| two-factor.regenerate-recovery-codes | POST /user/two-factor-recovery-codes | auth, password.confirm | – | 302 back (status string: verify) | as above |

**App routes** (routes/web.php)

| Route name | Method and path | Middleware | Fields and rules | Success | Errors |
|---|---|---|---|---|---|
| home | GET / | – | – | 302 /login (signed out) or 302 /miners | – |
| miners.index | GET /miners | auth | page | 200: the user's miners, newest first, 25 per page, or the empty state with a link to `miners.create` | 302 /login |
| miners.create | GET /miners/create | auth | – | 200 | 302 /login |
| miners.store | POST /miners | auth | name required\|string\|max:100; ip_address required\|string\|ip; pool_url required\|string\|StratumPoolUrl (stored canonical); worker_name required\|string\|max:64\|regex:`/\A[A-Za-z0-9._-]+\z/`; other fields such as user_id are ignored | 302 /miners, "Miner added." | 302 back with errors (422 JSON); 419; 302 /login |
| miners.show | GET /miners/{miner} | auth, can:view,miner | history_page | 200: details, pool change form, history (time UTC, old, new, IP), newest first, 25 per page | uniform 404 for not-owned (logged) or missing; 302 /login |
| miners.pool-url.update | PATCH /miners/{miner}/pool-url | auth, throttle:pool-change, can:update,miner | pool_url required\|string\|StratumPoolUrl; every other field ignored | 302 /miners/{id} with "Pool URL changed." (miner updated and audit row written) or "The pool URL is the same as before. Nothing changed." (no write) | uniform 404 (counted; logged when not owned); 302 back with `pool_url` error (counted); 429 on the 6th request per minute per user (logged, no write); 302 back with "changed while you were editing" on a concurrent change; 419 or 302 /login (not counted) |
| profile.show | GET /profile | auth | – | 200: picture, upload form, link to 2FA settings | 302 /login |
| profile-pictures.store | POST /profile-pictures | auth | picture required\|file\|max:2048\|mimes:jpg,jpeg,png,webp\|dimensions:max_width=4000,max_height=4000, then the ImageSanitizer gate | 302 /profile, "Profile picture updated."; old file deleted | 302 back with `picture` error (422 JSON), nothing stored, logged; over 12 MB: nginx 413 (7.4 amendment, ADR-25, RR6); 419; 302 /login |
| profile-pictures.show | GET /profile-pictures/{user} | auth, can:viewProfilePicture,user | – | 200, body is the stored WebP. Headers: `Content-Type: image/webp` (fixed), `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `Cache-Control: private, no-store` (10.7), `Content-Disposition: inline` | uniform 404 for another user, no picture or missing file; 302 /login |
| settings.two-factor | GET /settings/two-factor | auth, password.confirm | – | 200 with `Cache-Control: no-store` | 302 /user/confirm-password |
| health | GET /up | none (outside the web group, so no session) | – | 200 `text/plain` "OK", no external resources (task 4) | – |

## Data model
```mermaid
erDiagram
  users ||--o{ miners : owns
  users ||--o{ pool_change_logs : made
  miners ||--o{ pool_change_logs : history
  users {
    bigint id PK
    string name
    string email UK "lowercased"
    string password "Argon2id hash"
    text two_factor_secret "encrypted, nullable"
    text two_factor_recovery_codes "encrypted, nullable"
    timestamp two_factor_confirmed_at "nullable"
    string profile_picture_path "nullable, random name"
  }
  miners {
    bigint id PK
    bigint user_id FK
    string name
    string ip_address
    string pool_url "canonical"
    string worker_name
  }
  pool_change_logs {
    bigint id PK
    bigint miner_id FK
    bigint user_id FK
    string old_pool_url
    string new_pool_url
    string ip_address
    timestamp created_at "UTC"
  }
```

**users** (skeleton columns plus Fortify and our own)
- Skeleton: id; name string(255) not null; email string(255) not null, unique; email_verified_at nullable (unused); password string not null (Argon2id through the `hashed` cast or `Hash::make`; `HASH_DRIVER=argon2id`, ADR-34); remember_token nullable; timestamps.
- Fortify: `two_factor_secret` text nullable, **encrypted**; `two_factor_recovery_codes` text nullable, **encrypted** (JSON of 8 codes); `two_factor_confirmed_at` timestamp nullable.
- Ours: `profile_picture_path` string(64) nullable: a file name relative to the `profile_pictures` disk, never a path from input.
- Both encrypted columns use APP_KEY. Rotation would go through `APP_PREVIOUS_KEYS`.

**miners**
- id; `user_id` foreignId → users.id, **restrictOnDelete**, not null.
- name string(100) not null; ip_address string(45) not null; pool_url string(255) not null (canonical); worker_name string(64) not null; timestamps.
- Index (user_id, id) for the owner's list, newest first.

**pool_change_logs**
- id; `miner_id` foreignId → miners.id, **restrictOnDelete**; `user_id` foreignId → users.id, **restrictOnDelete**.
- old_pool_url string(255) not null; new_pool_url string(255) not null; ip_address string(45) not null; `created_at` timestamp not null (the app timezone is UTC). No `updated_at`.
- Indexes (miner_id, id) and (user_id).
- Triggers, created with `DB::unprepared` in `up()` and dropped in `down()`; SQLite only, guarded by driver:
  - `BEFORE UPDATE ON pool_change_logs BEGIN SELECT RAISE(ABORT, 'pool_change_logs is append-only'); END`
  - the same for `BEFORE DELETE`;
  - `pool_change_logs_no_replace`: `BEFORE INSERT … WHEN EXISTS (SELECT 1 FROM pool_change_logs WHERE id = NEW.id)`. SQLite's `REPLACE` deletes without firing delete triggers unless `recursive_triggers` is on, so without this trigger a raw `REPLACE INTO` could overwrite an audit row (found in task 8; lead decision 2026-12-08).

**Other tables**
- Skeleton tables stay: `cache` and `cache_locks` (rate limiter and 2FA replay), `jobs`, and `password_reset_tokens` (unused).
- `sessions` is unused because of file sessions.
- The published passkeys migration is deleted.

**Migrations, in order**
1. `0001_01_01_000000_create_users_table` (skeleton)
2. `0001_01_01_000001_create_cache_table` (skeleton)
3. `0001_01_01_000002_create_jobs_table` (skeleton)
4. `2014_10_12_200000_add_two_factor_columns_to_users_table` (published by Fortify; sorts after the `0001_…` files)
5. `2026_12_xx_000001_add_profile_picture_path_to_users_table`
6. `2026_12_xx_000002_create_miners_table`
7. `2026_12_xx_000003_create_pool_change_logs_table` (with triggers)

Factories: User (with a `withTwoFactor()` state), Miner, PoolChangeLog.

## Error handling
**User-facing messages**

| Situation | Response | Message |
|---|---|---|
| Wrong email or password | 302 back | "These credentials do not match our records." (Fortify `auth.failed`) |
| Login or 2FA throttled | 429 page | "Too many attempts. Try again in :seconds seconds." |
| Invalid 2FA code | 302 back | Fortify's message, shown in the error summary |
| Invalid form field | 302 back | Field message plus an error summary linked to the field |
| Pool URL changed / unchanged | flash | "Pool URL changed." / "The pool URL is the same as before. Nothing changed." |
| Concurrent pool change | 302 back | "This miner's pool URL changed while you were editing. Check the current value and try again." |
| Pool change rate limited | 429 page | "Too many pool changes. Wait :seconds seconds and try again." |
| Upload rejected | field error | "The file must be a JPEG, PNG or WebP image." / "The image must be 2 MB or smaller." / "The image must be at most 4000 × 4000 pixels." |
| Not found or not owned | uniform 404 | "Page not found." |
| CSRF failure (signed in) | 419 page | "This page expired. Reload it and try again." |
| Unexpected error | 500 page | "Something went wrong." (no details; `APP_DEBUG=false`) |

- An image decode or encode failure is never a 500: ImageRejected becomes `ValidationException::withMessages(['picture' => …])`.
- A database failure during a pool change rolls back the miner update and the audit row together (6.2), then shows the 500 page and logs the exception.

**Logging (NFR-5)**
- Channel `security`, JSON lines to stderr, level `warning`.
- Fields: `event`, `user_id`, `ip`, `route` (route name), `method`, `reason`, plus `miner_id` where relevant.
- Events:
  - `miner.access_denied` (reason `not_owner`) from MinerPolicy.
  - `pool_change.rate_limited` from the limiter's `response()` callback.
  - `upload.rejected` from `UpdateProfilePictureRequest::failedValidation()` (reason = failed rule keys) and from StoreProfilePicture (reason `type`, `dimensions`, `undecodable` or `encode`).

**Never logged (NFR-4):** request input, passwords, TOTP codes, recovery codes, 2FA secrets, session IDs and cookies, uploaded file contents or client file names.
- `dontFlash` adds `code` and `recovery_code` to the skeleton's password fields.
- `zend.exception_ignore_args=On` keeps argument values out of stack traces.
- SecurityLog accepts only IDs and fixed reason codes.

## Security
Design-level controls (the security consult adds the STRIDE table):
- **Ownership:** MinerPolicy runs as `can:` route middleware with denyAsNotFound. Every collection query goes through `$request->user()->miners()`. A uniform 404 renderer gives the same response for not-owned and missing, with debug on or off and for HTML or JSON.
- **CSRF and sessions:** a token on every state-changing request (RequireCsrfToken). Cookies are SameSite=Lax and HttpOnly. The session ID is regenerated at sign-in and after 2FA; logout invalidates the session. File sessions mean no IP or user agent is stored per session.
- **Authentication:**
  - Argon2id (ADR-34), minimum 12 characters, common passwords refused from a bundled list (ADR-35), email canonicalised.
  - Sign-in throttled 5/min per email and IP; challenge throttled 5/min per pending user.
  - A TOTP code is refused unless its time step is newer than the last step accepted for that secret (ADR-30).
  - 2FA secret and recovery codes are encrypted with APP_KEY.
  - 2FA management needs a password confirmation within 15 minutes; the settings page sends `no-store`.
- **Input:** `validated()` data and `$fillable` only. `user_id` always comes from the session. The pool URL goes through a strict allow-list parser and is shown only as escaped text. Blade `{{ }}` only.
- **Upload: why a disguised script can never run** (re-encoding alone is not the guarantee):
  0. A file whose client name ends in a PHP-executable extension is rejected (7.11). A file whose raw bytes contain `<?php` (any case) or `__HALT_COMPILER` is rejected before decoding (7.12, ADR-36).
  1. The file is accepted only if its content decodes as JPEG, PNG or WebP, within size and dimension limits checked before decoding.
  2. Only a newly encoded lossy WebP is stored. It is resampled onto a new canvas, so pixel-level payloads and metadata do not survive.
  3. The stored name is a random 40 characters plus `.webp`.
  4. Files live in `storage/app/private` on a disk with no URL and `serve` off.
  5. Files are read back only through an authorised controller, with a fixed `image/webp` type, nosniff and a `sandbox` CSP.
  6. nginx runs only `index.php` and returns 404 for any other `.php`, and `public/` is not writable by PHP.
- **Audit:** append-only, enforced by model guards and SQLite triggers. No routes exist to edit or delete entries. Foreign keys restrict deletes.
- **Client IP:** no trusted proxies. nginx passes the real TCP peer to php-fpm as `REMOTE_ADDR`.
- **Headers:** NFR-2 headers plus a strict CSP. SecurityHeaders is global, so error pages and unknown-URL 404s get them too.
- **Secrets:** none in git (`.env`, `.env.*` except `.env.example`, `*.sqlite` ignored). The key is generated on first start only.
- **For the security consult:**
  - Login timing may reveal whether an email exists, even though the message is the same.
  - Registration shows "email already registered" by design (1.2).
  - `POST /user/confirm-password` is not throttled by Fortify.
  - The 2FA replay cache key is a global `md5(code)`.
  - IDs are sequential; existence is hidden by the uniform 404.
  - Image decoding costs CPU; an optional upload limiter could cap it.

### Threat model
Source: security-engineer consult (threat-model and privacy modes), 2026-12-07. Labels: **[V]** checked in upstream source, **[S]** long-standing framework behaviour, **[VS]** verify after scaffolding.

```mermaid
flowchart LR
  subgraph EXT["TB4/TB5: Internet services"]
    GH[("GitHub public repository")]
    REG["Registries: Packagist, npm, Docker Hub"]
  end
  subgraph HOST["TB3: Reviewer or developer machine (Docker host)"]
    BR["Browser"]
    SRC[("Source checkout")]
    DLOG[("Docker log store")]
    subgraph CT["TB1/TB2: Containers"]
      WS["nginx: static files from public/, everything else to index.php"]
      PUB[("public/: built assets only")]
      APP["Laravel in php-fpm: Fortify, policies, limiters, actions"]
      GD["GD decode and re-encode"]
      DB[("SQLite: users, miners, pool_change_logs, cache")]
      FS[("Private disk: storage/app/private/profile-pictures")]
    end
  end
  BR -- "F1 HTTP on 127.0.0.1: forms, uploads, session cookie, CSRF token" --> WS
  PUB -- "F2 static files, no app middleware" --> WS
  WS -- "F3 FastCGI, fixed script index.php" --> APP
  APP -- "F4 HTML, redirects, picture bytes" --> BR
  APP -- "F5 SQL via PDO" --> DB
  APP -- "F6 upload temp file" --> GD
  GD -- "F7 re-encoded bytes, server-chosen name" --> FS
  FS -- "F8 read by the owner's picture route" --> APP
  APP -- "F9 security events and errors to stderr" --> DLOG
  SRC -- "F10 build context, dev bind mount" --> CT
  GH -- "F11 clone and push" --> SRC
  REG -- "F12 image pull, composer install, npm ci at build" --> CT
```

**Trust boundaries:**
- **TB1, browser to web server (F1, F4):** all input is untrusted. Other sites open in the same browser can send requests to localhost.
- **TB2, web tier to file system:** only `public/` is served directly. `storage/` and the database are reached only through the app. This is the boundary that matters most for uploads.
- **TB3, containers to host:** the published port, the dev bind mount, the Docker log store and container privileges.
- **TB4, host to GitHub:** anything pushed is public and stays in the git history.
- **TB5, build to registries:** third-party code runs during the build.

**Assets:** accounts and sessions; TOTP secrets and recovery codes; the integrity of each pool URL (in real life a changed pool URL steals mining revenue); the integrity of the audit trail; profile pictures; APP_KEY; server integrity; the reviewer's machine.

**Risk** is likelihood × impact for the real deployment, a local Docker stack on loopback:
- High: H×H, H×M or M×H
- Medium: M×M, L×H or H×L
- Low: everything else

Threat IDs are TH01 to TH32. Requirement 10 and NFR-10 to NFR-12 came out of this threat model and were re-approved on 2026-12-07.

| ID | Threat (STRIDE) | Asset / flow | Risk | Mitigation in this design | Requirement |
|---|---|---|---|---|---|
| TH01 | E: IDOR on miners. Sequential IDs; a 403 response would confirm the miner exists. | Miners, history; F1→F5 | High | Scoped `user()->miners()` lists; MinerPolicy with `denyAsNotFound()`; uniform 404 renderer; guard test that loops over every `{miner}` route as another user | 4.2, 4.3, 3.7, 6.6, 8.1 |
| TH02 | E/T: mass assignment. `user_id` on create; other fields on a pool change; `profile_picture_path` or `two_factor_*` on users. | Miner and user rows | Medium | Explicit `$fillable` (User: name, email, password). Create through the relation with `validated()`. A pool change assigns only `pool_url`. Only the upload Action sets the picture path. `Model::shouldBeStrict()` outside production. | 3.2, 4.5, 7.6 |
| TH03 | E: upload leads to code execution. PHP renamed `.jpg`, `.php.jpg`, `.phtml`, `.phar`, null byte, `../` in the client name; `store()`/`hashName()` taking the extension from the sniffed MIME type. | Server; F6, F7 | Medium | Content gate (header type, then full GD decode). Store only the re-encoded WebP under `Str::random(40).'.webp'`. Never call `store`, `storeAs`, `hashName`, `guessExtension` or `getClientOriginal*` on the upload. Private disk, no `storage:link`, nothing written under `public/`. | 7.2–7.7, 8.2 |
| TH04 | T/E: polyglot image (PHP in EXIF, COM, tEXt, or after EOI/IEND) | Server; F6, F7 | Medium | Re-encode plus resample to at most 512 px drops metadata and pixel payloads. Tests assert a unique marker is gone, not that `<?` is absent. The main control is still that nothing ever executes (TH03, TH08). | 7.5, 8.3 |
| TH05 | I/T: content-type confusion: SVG or HTML "picture", MIME sniffing | Viewer session; F8→F4 | Low | Decode gate rejects SVG and HTML. Fixed `image/webp`, `nosniff`, `CSP: default-src 'none'; sandbox`, `Content-Disposition: inline` | 7.2, 7.8, 10.7 |
| TH06 | D: pixel flood or decompression bomb; large bodies; repeated heavy uploads | Availability; F1, F6 | Low | `getimagesize()` header check (≤ 4000 per side) before decoding; `max:2048`; php.ini and nginx ceilings; `memory_limit` 256M | 7.4, 10.6 |
| TH07 | E: memory-safety bugs in libgd, libjpeg, libpng, libwebp | Server; F6 | Medium | GD only, three formats, patched base image pinned by digest, non-root, image scan at the gate | NFR-12 |
| TH08 | E/I: web server runs or exposes files. [V] `artisan serve` executes any `*.php` under `public/` in any letter case and serves other files with no app headers. | Server, secrets; F2, F3 | Medium | nginx with a fixed `SCRIPT_FILENAME` of `public/index.php`; 404 for any `*.php`, dotfiles and `/storage/`. `public/` is read-only to PHP, and the web container holds no PHP files at all. | 7.7, NFR-12 |
| TH09 | E/I: IDOR on profile pictures; path traversal through a stored path | Pictures; F8 | Low | UserPolicy `viewProfilePicture` with denyAsNotFound. The stored name is server-generated (240 bits). The path never comes from input. | 7.6, 7.9 |
| TH10 | T/I: stored XSS through names, worker name, pool URL; `javascript:` as a link; values inside Alpine attributes; control or bidi characters | Sessions; F1→F5→F4 | Medium | `{{ }}` only. Pool URL shown as text, never as `href`. Anchored `\A…\z` patterns. Reject control and bidi characters in names. No user data in JavaScript or Alpine attributes. CSP without `unsafe-inline`. | NFR-1, 3.3, 3.6, 5.x, 10.10, NFR-10 |
| TH11 | T: CSRF. [V] CSRF is skipped under unit tests. [V] Laravel 13 accepts same-origin requests that carry no token. | Miner config, account; F1 | Low | RequireCsrfToken always demands a token. Logout is POST. CSRF tests switch the unit-test bypass off and must fail when protection is removed. | NFR-1 |
| TH12 | S: session fixation or hijack | Accounts | Medium | New session ID after both the password step and the 2FA step; logout invalidates the session; HttpOnly, SameSite=Lax; file driver. Cookie without `Secure` on http://localhost is RR1. | 1.8, 1.9, NFR-1 |
| TH13 | S: credential stuffing and spraying. [V] The login key is `lower(email)\|ip`, so one IP can try unlimited emails. | Accounts | Medium | 1.7; per-IP cap 10.5; common-password list 10.9; same failure message | 1.6, 1.7 |
| TH14 | S: brute force of 2FA codes. [V] 5/min per account with window ±1, about 2% success per day of nonstop guessing. | Accounts | Medium | 2.10; hourly cap 10.4; separate key prefixes for stacked limits; failures logged (NFR-11) | 2.10 |
| TH15 | S: TOTP replay. [V] Fortify's default provider keys the cache on `md5(code)` with a 60 s TTL while codes live up to 90 s, and stores the current step rather than the matched one. A next-step code can be replayed, and the `array` cache in tests hides this. | Accounts | Low, but it makes 2.8 untrue | Custom provider (ADR-30): it stores the **matched** step per secret in the database cache store for 300 s and refuses any step at or before it. | 2.8, 10.3 |
| TH16 | S: recovery-code reuse | Accounts | Low | Fortify replaces a used code [V]. Codes have about 119 bits. The challenge limit covers recovery codes. | 2.9, 2.10 |
| TH17 | E/S: someone with a live session enables 2FA with their own authenticator, or disables it | Accounts | Medium | `password.confirm` on every Fortify 2FA route, including enable [V]. `auth.password_timeout` = 900 s. Enabling and disabling are logged. | 2.11 (amended), NFR-11 |
| TH18 | I: TOTP secret disclosure (third-party QR service, logs, plain text in the database) | 2FA secrets | Low | QR code rendered on the server as an SVG data URI; secret shown only during setup; never logged; encrypted at rest | 2.1, 2.12 |
| TH19 | T/D: rate-limit bypass (key choice, trusting `X-Forwarded-For`, `array` store at runtime, 404s not counted) | Limiters | Medium | Pool limiter keyed by user ID. No trusted proxies. Database cache store at runtime (10.1). Throttle runs before bindings, so 404s count. | 1.7, 4.8, 6.5, 10.1 |
| TH20 | R/T: audit tampering. Query-builder updates skip model events; cascading foreign keys; a race records the wrong old value; spoofed IP. | Audit trail; F5 | Medium | Insert-only model, SQLite `BEFORE UPDATE`/`BEFORE DELETE` triggers, RESTRICT foreign keys, conditional `UPDATE … WHERE pool_url = old` inside a transaction, UTC. Host-level editing of the SQLite file is RR4. | 6.1, 6.2, 6.4, 6.5 |
| TH21 | I: debug pages, stack traces with arguments, `X-Powered-By` | Secrets, personal data | Medium | APP_DEBUG=false on the reviewer stack. php.ini production values (`display_errors=Off`, `expose_php=Off`, `zend.exception_ignore_args=On`). Generic error pages. `#[\SensitiveParameter]` on password parameters. | 10.1, 10.2 |
| TH22 | I: secrets or data in the public repo (`.env`, APP_KEY in compose or phpunit.xml, SQLite file, logs, an image layer) | APP_KEY, data | High | `.gitignore` and `.dockerignore`. The key lives only in the volume (ADR-22). Secret scan before the first commit and at the gate. Seeders use `example.com` and documentation IP ranges. | NFR-3 |
| TH23 | I/E: APP_KEY compromise | Accounts | Medium | One key per install, never committed; server-side sessions; rotation through `APP_PREVIOUS_KEYS` | NFR-3, 2.12 |
| TH24 | I: logs leak secrets (reset links, unknown-account emails, request bodies), log injection, unbounded Docker logs | Secrets, personal data | Medium | JSON `security` channel with IDs and reason codes only. Password reset disabled (10.8). Compose log rotation. | NFR-4, NFR-5, 10.8 |
| TH25 | SSRF | — | Not applicable | No outbound calls. The app container sits on an internal network. `Http::preventStrayRequests()` in tests. `Password::uncompromised()` is not used. | Out of scope |
| TH26 | E/T: supply chain (packages, base images, Composer plugins, CI actions) | Reviewer host, app | Medium | Both lockfiles committed; `composer audit` and `npm audit` at the gate; images pinned by digest; official composer and node images; explicit `allow-plugins`; first-party packages preferred | NFR-12 |
| TH27 | E: reviewer host exposure (port on all interfaces, privileged container) | Reviewer machine | Low | `127.0.0.1` only; non-root; `cap_drop: [ALL]`; `no-new-privileges`; no `docker.sock` | NFR-12 |
| TH28 | E/I: scaffold features outside the spec (delete account, profile and password update, reset, passkeys) | Accounts, audit | Medium | Fortify features limited to registration and 2FA; passkeys migration deleted; route-inventory test | 10.8 |
| TH29 | I: account enumeration | Account existence | Low | Same sign-in message; no reset feature. The registration message (1.2) is RR2. | 1.2, 1.6 |
| TH30 | I: browser-side leakage (back button after logout, third-party assets) | Personal data | Low | `Cache-Control: no-store` on signed-in pages; self-hosted assets only | NFR-10 |
| TH31 | T: pool URL parser confusion (userinfo tricks, percent-encoding, look-alike hosts, trailing newline) | Miner config | Low | One anchored grammar (ADR-32), ASCII hosts only, `filter_var` for IPs, canonical form | 5.1–5.6 |
| TH32 | E: Livewire component state tampering | — | Not applicable | Livewire is not used (ADR-2) | — |

### Privacy review
These are engineering findings, not legal advice. This is a local demo with fake data, so the proportionate controls are minimisation, EXIF stripping, no third-party flows and a clear README statement.

| Data | Purpose | Where stored | Retention (demo) | Who can see it |
|---|---|---|---|---|
| users.name, users.email | Display, sign-in | `users` | Life of the account (no deletion) | Owner |
| Password hash | Authentication | `users` | Account life | Nobody |
| TOTP secret, recovery codes (encrypted) | 2FA | `users` | Until 2FA is disabled | Owner, during setup only |
| Profile picture (re-encoded, no EXIF) | Recognition | Private disk | Until replaced (7.10) | Owner only |
| Miner name, pool URL | Configuration | `miners` | Forever | Owner |
| **Miner IP address** | Identifies the machine, often the owner's home IP | `miners` | Forever | Owner |
| **Worker name** | Pool worker ID, may hold a wallet address | `miners` | Forever | Owner |
| Audit entry (user, miner, old and new URL, **IP**, time) | Security accountability | `pool_change_logs`, append-only | Forever | Owner (6.6) |
| Rate-limiter keys (`lower(email)\|ip`, user ID) | Throttling | `cache` table | About 1 minute | Nobody |
| Security log entries (user ID, IP, route, reason) | Detection (NFR-5) | Container stderr | Until the container is removed; rotated | Operator |

File sessions mean no per-session IP or user agent is stored in the database (ADR-15).

**Findings:**
- **P1:** the personal-data list in product.md must include the miner IP, worker name, audit and log IPs, and rate-limiter keys, or NFR-4 cannot be tested. Proposed steering update.
- **P2:** password-reset links are bearer secrets and would land in the log. Resolved by 10.8.
- **P3:** EXIF/GPS stripping needs its own test. Covered by fixture B2 (Testing strategy TS2).
- **P4:** audit IPs are personal data kept forever. Locally they are the Docker gateway address. The README states the purpose, the demo retention, and what production would do (a defined period, then pseudonymise).
- **P5:** no third-party browser requests, no HIBP call.
- **P6:** a worker name may hold a wallet address. One README sentence.
- **P7:** never log the submitted email of an unknown account. Rotate Docker logs.
- **P8:** account deletion and export are out of scope. A README paragraph explains what production would need.

### Residual risks: open, not accepted
The user decides on these at the verification gate. `spec.json` `accepted_risks` stays empty until then.
- **RR1:** session cookie without `Secure` or the `__Host-` prefix on http://localhost.
- **RR2:** registration reveals whether an email is already registered (1.2; ASVS 6.3.8 is level 3).
- **RR3:** audit IPs are the Docker gateway locally, and entries are kept forever.
- **RR4:** anyone with host access can edit the SQLite audit rows (no hash chain).
- **RR5:** with TOTP window ±1, a code is accepted for up to about 90 s (ASVS 6.5.5 asks for 30 s at level 2).
- **RR6:** uploads above 12 MB get an nginx 413 page with no field error and no log entry carrying a user ID.
- **RR7:** no personal-data export or erasure.

## Testing strategy
Source: test consult (strategy mode), 2026-12-07. Section IDs are TS0–TS9. Test-plan items TD1–TD12 are what the plan needs from the design; the sections above are authoritative for names.

### TS0. Conventions
- **Runner.** I prefer **PHPUnit** (11/12, attribute style):
  - `composer create-project laravel/laravel` ships it, and that is the likely scaffold path on a Docker-only host.
  - It needs no extra package. tech.md prefers first-party, and every third-party package must be justified.
  - `#[DataProvider]` handles the URL and fixture tables, and `#[Group]` handles traceability.
  - Reviewers can read it without knowing Pest.
  - If the chosen starter kit ships Pest, use Pest with the same file names: `it('4.8 …')->group('req-4.8')`, plus datasets. Nothing else in this plan depends on the runner.
- **Naming and traceability.** Each test method is named `test_<id>_<behaviour>`, e.g. `test_4_8_sixth_request_gets_429_and_changes_nothing`. It also carries one `#[Group('req-4.8')]` per criterion it proves. NFRs use `req-nfr1a` and so on. Run one criterion with `php artisan test --group=req-8.1`.
- **Layout.** Use `tests/Feature/<Area>/…Test.php` and `tests/Unit/<Area>/…Test.php`. Helpers go in `tests/Support/`: `ImageFixtures`, `ImageInspector`, `Totp`, `LogCapture`, `RouteInventory`, `PoolUrlCases`, `FixedClockGoogle2FA`.
- **Determinism.**
  - Freeze time with `freezeTime()` / `travelTo('2026-12-07 10:00:00 UTC')` in every test that reads time.
  - Seed Faker with `fake()->seed(20261207)`. Assertions only use values the test set itself.
  - Use reserved test data only: emails `@example.com`, IPs from RFC 5737/3849 (192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24, 2001:db8::/32), pool hosts `*.example.com`.
- **Base `tests/TestCase.php` setUp:**
  - `withoutVite()`, so tests need no `npm run build` (8.5).
  - `Http::preventStrayRequests()` and `Process::preventStrayProcesses()`, for the out-of-scope rule of no outbound calls.
  - A guard that fails fast unless the default connection is SQLite `:memory:`. This stops `RefreshDatabase` from wiping a dev database when compose env vars or a cached config win over `phpunit.xml`.
- **`phpunit.xml`.** Set `force="true"` on `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=array`, `HASH_DRIVER=argon2id` and low-cost `ARGON_MEMORY=1024`, `ARGON_TIME=1`, `ARGON_THREADS=1` (speed only; the algorithm stays the same).
  - Point `bootstrap="tests/bootstrap.php"` at a file that generates a throwaway random `APP_KEY` when none is set. This satisfies both 8.5 (clean checkout, no `.env`) and NFR-3 (no committed key). In Docker the `test` service's entrypoint already creates an ephemeral key file (ADR-22); this bootstrap is the fallback.
- **Datasets.** PHPUnit data providers are static and run before the app boots. They hold plain values only, such as URL strings and fixture-builder names. Fixtures are built inside the test.
- **No parallel runner** (paratest would be an extra package). The suite is small.

### TS1. Test levels and tools (brief item 1)
| Level | What | Tools |
|---|---|---|
| Unit (pure PHP, no app boot) | Stratum pool-URL rule (5.1–5.5); fixture builders and byte inspectors self-tests | PHPUnit TestCase. If the rule needs the container, move it to Feature. |
| Feature (HTTP through the Laravel kernel, in-memory SQLite) | Everything else in R1–R7, 8.1–8.3, NFR-1/2/4/5/7 | `RefreshDatabase`, `actingAs`, `withSession`, `withServerVariables(['REMOTE_ADDR'=>…])`, `withHeader`, `withCookie`, `freezeTime`/`travel`, `Storage::fake('<picture disk>')`, real `UploadedFile` objects (TS2), `Event::listen`, Monolog `TestHandler` (TS6), `assertSeeInOrder`, PHP 8.4 `Dom\HTMLDocument` for markup checks (fallback: `DOMDocument` + `DOMXPath`) |
| In-suite repo and container checks (still part of `php artisan test`) | Platform (GD formats, ini values), repository hygiene, README structure and links, criterion coverage, Pint wrapper | Filesystem reads, `gd_info()`, `ini_get()`, Symfony `Process` for Pint |
| Verification gate (manual or tool) | Fresh-clone run (8.5, NFR-8); curl checks against the running container (7.7 static serving, upload ini limits); keyboard, focus and contrast walkthrough (NFR-6); README review checklist (9.x) | `docker compose`, curl. Optional a11y tooling, see TS6. |

**Storage::fake vs the real private disk.**
- Upload tests use `Storage::fake('<picture disk>')`. It is a real temporary directory, cleaned per test, so stored bytes can be read.
- 7.7 alone uses the real disk config and one real write, cleaned up in `tearDown`.

**Where the in-process harness differs from production**, and how each test restores real behaviour:
| Area | In-process behaviour (expected) | Restoration / check |
|---|---|---|
| CSRF | `ValidateCsrfToken` skips verification while running unit tests | `CsrfProtectionTest` binds a subclass with `runningUnitTests()` returning false: `$this->app->instance(ValidateCsrfToken::class, new class($this->app, $this->app['encrypter']) extends ValidateCsrfToken { protected function runningUnitTests() { return false; } });` (match the parent signature). Fallback: assert the CSRF middleware is in the `web` group and the except list is empty, plus a manual curl POST without a token returns 419. |
| Upload MIME | `UploadedFile::fake()` and `createWithContent()` report the MIME type from the **file name**, not the content | Build real `new UploadedFile($tmpPath, $clientName, $clientMime, UPLOAD_ERR_OK, true)`. Symfony then sniffs the content, as in production. Never use `fake()` for security fixtures. |
| PHP upload limits | `upload_max_filesize` and `post_max_size` are not applied | `PlatformTest` asserts the container ini values let the app's 2 MiB rule fire first: `upload_max_filesize` ≥ 3M, `post_max_size` ≥ 4M. The gate posts a 2.5 MB file with curl. |
| Static serving (7.7) | The kernel only sees Laravel routes | Path and config assertions (TS2.4) plus a curl check of `/storage/<name>` in the gate |
| Session cookie and state (1.8, 1.9, NFR-1c) | The array driver emits no `Set-Cookie`. The session store instance and the guard's cached user persist across requests in one test. | Set `config(['session.driver'=>'file'])`, the runtime driver (ADR-15), with `session.files` pointing at a per-test temporary directory, before the first request. Send the cookie explicitly with `withCookie(config('session.cookie'), $id)`. A `startNewBrowserRequest()` helper runs `$this->app['auth']->forgetGuards(); $this->app['session']->forgetDrivers(); $this->app->forgetInstance('session.store');`. Every such test has a positive control, so a broken helper fails loudly. |
| Clocks | `travel()` moves Carbon (cache TTL, rate limiter, timestamps) but not `time()`/`microtime()` | TOTP: fixed-clock engine (TS3). Password-confirmation expiry: set `auth.password_confirmed_at` in the session directly. Rate limiters: Carbon, so `travel` works (confirm). |
| Security headers | Headers set by a web server are not visible in-process | The design sets them in app middleware (TD5) |
| Remote IP | `REMOTE_ADDR` defaults to 127.0.0.1 | `withServerVariables(['REMOTE_ADDR'=>'203.0.113.7'])` |

### TS2. Upload fixtures (brief item 2)
> **Superseded in part by ADR-36 (2026-12-08), as built in task 14a:**
> - A8, B1–B4, B3b and B5 (`photo.php`) are now **rejected** cases (7.11 and 7.12), not accepted ones.
> - Neutralisation is proven with B6 (a PNG with the marker compressed in a `zTXt` chunk) and B2n (EXIF GPS with the marker and no PHP).
> - Fixture lists: `phpExtensionNameCases()` (rejected), `acceptedCarrierCases()` (B2n and B6), and `misleadingNameCases()` (accepted: a PNG named photo.jpg sent as image/gif or text/plain).
> - 7.4 peak memory is measured as growth during the request (< 64 MB).
All fixtures are generated in code at test time with GD. The images are small with fixed colours, so the output is deterministic. No binary files are committed or downloaded.
- Constant `MARKER = 'MINERTEST-PAYLOAD-7f3a9c'`.
- Payload `<?php /*MINERTEST-PAYLOAD-7f3a9c*/ system($_GET['c']); ?>`.
- Base images: `jpeg()`, `png()` and `webp()` use `imagecreatetruecolor` plus a fixed fill, captured with `ob_start(); imagejpeg|imagepng|imagewebp; ob_get_clean()`. `gif()` uses `imagegif`.
- Wrapper: `ImageFixtures::upload($bytes, $clientName, $clientMime)` writes to `tempnam()` and returns a real `UploadedFile` in test mode.

**TS2.1 Payload files (a).** Each must fail validation and store nothing.
| ID | Bytes | Client name / type |
|---|---|---|
| A1 | the payload only | `shell.jpg` / `image/jpeg` (**8.2**) |
| A2 | the payload only | `shell.php.jpg` / `image/jpeg` |
| A3 | the payload only | `avatar.png` / `image/png` (spoofed type) |
| A4 | `"GIF89a"` + payload | `avatar.gif` / `image/gif` and `avatar.jpg` / `image/jpeg` |
| A5 | `<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>` | `avatar.svg` / `image/svg+xml` and `avatar.png` / `image/png` |
| A6 (extra) | a real GIF from `imagegif` | proves GIF is not an allowed image |
| A7 (extra) | `<html><script>…</script></html>`; an empty file; the first half of a real JPEG | must give a validation error, not 500 (GD warnings become exceptions) |
| A8 (extra) | a real PNG | names `../../public/x.php` and `"x.php\0.jpg"`; accepted, stored under a server name only |
- Control: assert `@imagecreatefromstring($bytes) === false` for A1–A5 before upload.

**TS2.2 Real images carrying PHP (b).** Each must be accepted and stored re-encoded.
- **B1, JPEG COM:** `substr($jpg,0,2)."\xFF\xFE".pack('n',strlen($p)+2).$p.substr($jpg,2)`. This inserts a comment segment right after SOI. No checksum is involved. Payload max is 65,533 bytes.
- **B2, JPEG EXIF with GPS:** insert an APP1 segment after SOI: `"\xFF\xE1".pack('n',len+2)."Exif\0\0".$tiff`. `$tiff` is little-endian: `"II*\0".pack('V',8)`, then IFD0 with 2 entries:
  - `0x010E` ImageDescription: ASCII, count = len(payload)+1, offset → payload.
  - `0x8825` GPS IFD pointer: LONG.
  - Next-IFD = 0.
  - GPS IFD: `0x0001` LatitudeRef "N"; `0x0002` Latitude as 3 RATIONALs; `0x0003`/`0x0004` for longitude.
  - Then the data area. Offsets are relative to the TIFF header. No checksum is involved.
- **B3, PNG tEXt:** `chunk = pack('N',strlen($d)).'tEXt'.$d.pack('N',crc32('tEXt'.$d))` with `$d = "Comment\0".$payload`. Insert it before IEND: `substr($png,0,-12).$chunk.substr($png,-12)`. The CRC is recomputed per chunk.
- **B3b (extra), PNG eXIf:** the same chunk method, carrying the B2 `$tiff`.
- **B4, trailing bytes:** `$jpg."\n".$payload` (after FFD9) and `$png.$payload` (after IEND).
- **B5 (7.2/7.6):** a real PNG named `photo.php` or `photo.jpg`, with client type `text/plain` or `image/gif`. It must be accepted and stored under a random name with the extension of the encoded format.
- Control for B1–B4, before upload: the image decodes (`imagecreatefromstring !== false`), and the bytes contain `<?php` and MARKER. The same self-checks run in `tests/Unit/Support/ImageFixturesTest.php`.

**TS2.3 Oversize (c).** Each must fail validation and store nothing. Boundary controls must be accepted.
- **C1, size:** a real PNG plus an ancillary private chunk `prVt` filled with `"\0"`. Pad the total to exactly 2,097,153 bytes. The control at exactly 2,097,152 bytes is accepted. The default reading of "2 MB" is 2 MiB, Laravel's `max:2048`; see TS9.
- **C2, real dimensions:** palette PNGs at 4001×1 and 1×4001 are rejected. The control at 4000×4000 (palette, solid colour, a few KB) is accepted. It also guards against out-of-memory errors in decode and re-encode.
- **C3, PNG header bomb:** start from a 1×1 PNG.
  - `substr_replace($png, pack('NN',50000,50000), 16, 8)` rewrites the IHDR data.
  - Recompute the IHDR CRC with `substr_replace($png, pack('N', crc32(substr($png,12,17))), 29, 4)`.
- **C4, JPEG header bomb:** walk the segments to SOF0 (`FFC0`). Write height and width as uint16 big-endian at SOF offset +5 and +7, both 65000. No checksum is involved.
- **C5, WebP header bomb:** for a GD lossy WebP, precondition `substr($w,12,4)==='VP8 '`. Write `pack('vv',16383,16383)` at offset 26 (after the frame tag and the `9D 01 2A` start code). No checksum is involved.
- Controls for C3–C5: `getimagesizefromstring` reports the claimed size before upload.
  - The test calls `memory_reset_peak_usage()` before the request and asserts peak memory stays under 64 MB. This proves the dimensions were checked from the header, without decoding.

**TS2.4 Assertions on the stored file** (helper `ImageInspector`):
- Exactly one file exists on the disk. Its path equals `users.profile_picture_path`.
- **Server-generated name:**
  - It matches `/^[A-Za-z0-9]{32,}\.(jpe?g|png|webp)$/` (or the ULID/UUID pattern the design picks).
  - It does not contain the client base name.
  - Uploading the same bytes twice gives two different names.
- **The extension matches the format:** map `getimagesizefromstring($stored)[2]` to the extension.
- **Re-encoded:**
  - The SHA-256 of the stored file differs from the upload.
  - The stored file decodes, with the expected dimensions.
- **No payload:**
  - `stripos($stored,'<?php')===false`, `strpos($stored,'<?=')===false` and `strpos($stored,MARKER)===false`.
  - Determinism note: the outputs are deterministic, so a chance 3-byte `<?=` match would fail on every run, not intermittently.
- **Metadata structure.** Assert specific blocks are absent, not "no metadata at all". GD's own `CREATOR: gd-jpeg` COM segment is allowed.
  - JPEG: walking the segments from SOI to SOS finds no APP1 (Exif or XMP) and no APP13. Any COM segment has no MARKER. There are no bytes after EOI.
  - PNG: chunk types are a subset of {IHDR, PLTE, tRNS, IDAT, IEND, sRGB, gAMA, cHRM, pHYs, bKGD}. There is no tEXt, zTXt, iTXt, eXIf or prVt, and nothing after IEND.
  - WebP: there is no EXIF or `XMP ` chunk, and the RIFF size equals the file length minus 8.
  - These are byte-level checks with no dependency on `ext-exif`.
- **"Store nothing"** (7.3/7.4/8.2):
  - The fake disk's `allFiles()` is empty and the user's column is null.
  - Extra: file listings of `storage/app` and `public/` are identical before and after.
- **7.7, real disk:**
  - `realpath` of the disk root is under `storage_path()` and not under `public_path()`.
  - The disk config has no `url`, its visibility is not public, and `serve` is false or absent. Laravel 12+ local disks may default to `serve => true`, which registers a signed `/storage/{path}` route.
  - `public/storage` is absent or does not point at the disk root.
  - One real upload lands under the private root, and no file with that name exists under `public/`.
  - The route inventory shows no route serving the disk other than the authenticated picture route.
- **Known residual risk (README, not a test):** payloads crafted to survive GD recompression are not fixtures. The defence against them is private storage, serving only through the controller with `nosniff`, a server-chosen extension, and never including the file as PHP.

### TS3. 2FA (brief item 3)
- **Secrets and codes.** A `UserFactory->withTwoFactor()` state does the following:
  - Generates a real base32 secret through the app's 2FA provider.
  - Stores `encrypt($secret)` and `encrypt(json_encode($codes))`, with 8 codes and `two_factor_confirmed_at = now()`.
  - Tests read the secret back with `decrypt($user->fresh()->two_factor_secret)`.
- **Clock.** google2fa reads `microtime()`, so `travel()` does not move it. Bind a fixed-clock engine in 2FA tests:
  - `final class FixedClockGoogle2FA extends Google2FA { public int $step; public function getTimestamp(): int { return $this->step; } }`
  - Set `$engine->step = intdiv(strtotime('2026-12-07 10:00:00 UTC'), 30)`.
  - Bind `$this->app->instance(Google2FA::class, $engine)`, and re-bind Fortify's provider contract as `new TwoFactorAuthenticationProvider($engine, $app->make('cache.store'))`. Binding the contract works however Fortify resolves the engine.
  - Codes come from `Totp::code($user)`, which is `$engine->getCurrentOtp($secret)`.
  - Fallback: use the real clock plus a helper that waits until at least 5 s remain in the current 30 s step before generating a code.
- **Invalid code.** `Totp::invalidCode($user)` steps from the current code until `!$engine->verifyKey($secret, $c, 4)`. It is never a fixed `000000`.
- **Password confirmation.** If the confirmPassword option is on, setup and settings tests run with `withSession(['auth.password_confirmed_at' => time()])`.
- **2.1:** after setup starts, the settings page contains the QR SVG and the secret as text, compared after stripping spaces. It also contains exactly `$user->twoFactorQrCodeSvg()`, and the otpauth URL holds `secret=<same>`. Fallback: the QR JSON endpoint's `url` contains the secret.
- **2.2:** confirming with `Totp::code` sets `two_factor_confirmed_at`.
- **2.3:** confirming with an invalid code leaves `two_factor_confirmed_at` null and shows an error in the design's error bag. Control: the next sign-in does **not** reach the challenge, which proves the `confirm` option is on.
- **2.4:** the page lists all 8 decrypted codes.
- **2.5:** the correct password redirects to the challenge, and `assertGuest()` holds. The challenge page offers both the code and the recovery-code inputs.
- **2.6:** while sign-in is pending, every protected GET route from `RouteInventory` redirects to sign-in and the user stays a guest.
- **2.7:** a dataset of bad codes (invalid, 5 digits, 7 digits, letters) and bad recovery codes (an unknown one, one from another user). All are refused, and the user stays a guest.
- **2.8 replay:**
  1. Sign in with code C.
  2. Sign out.
  3. Enter the password again and submit C: refused.
  - Control: `$engine->step++` produces a fresh code, which is accepted.
- **2.9:** sign in with `codes[0]`. The decrypted list no longer contains it. Sign out, sign in again with `codes[0]`: refused. Control: `codes[1]` works.
- **2.10:** see TS4.
- **2.11:** without the confirmation timestamp, DELETE disable and POST regenerate redirect to the confirm-password page, and the 2FA columns are unchanged.
  - An expired timestamp, `time() - config('auth.password_timeout') - 1`, behaves the same.
  - A wrong password at confirm leaves no timestamp.
  - Control: with a fresh timestamp, disable and regenerate both succeed.
- **2.12:** read the raw columns with `DB::table('users')->where('id',$id)->value(...)`:
  - The value is not the plain secret and does not contain it.
  - It contains none of the codes.
  - `decrypt($raw)` round-trips.
  - Re-check after recovery-code replacement and after regeneration.
  - Extra: `toArray()` hides both columns.

### TS4. Rate limits (brief item 4)
- **Isolation between tests.** Each test boots a fresh app with `CACHE_STORE=array`, so limiter state cannot leak. If the design puts the limiter on the database store, `RefreshDatabase` rolls it back. `TestCase` asserts the cache store is not `file`. No `RateLimiter::clear()` is needed.
- **Window.** Every limiter test starts with `freezeTime()`, so all requests share one instant. Assertions hold for both fixed and sliding windows: refused at T+59 s, allowed at T+61 s, via `travel()`.
- **4.8:**
  - (a) 5 valid changes, then a 6th valid one: 429 with `Retry-After`. The raw pool URL equals the 5th value, and the audit count is 5.
  - (b) "Every request counts": a mix of 1 invalid URL, 1 unchanged URL, 1 request for another user's miner (404), 1 request for a missing miner (404) and 1 valid change. The 6th, valid, request gets 429 and nothing changes.
  - (c) Per user: user B is unaffected, and user A is still refused when sending from another IP.
  - (d) At +59 s still 429; at +61 s the change succeeds.
- **1.7:** 5 wrong-password attempts for (alice@example.com, 198.51.100.1).
  - The 6th, with the **correct** password, is refused (429 by default) and the user stays a guest.
  - "Without checking the password": collect auth events with `Event::listen([Attempting::class, Validated::class, Failed::class, Login::class], …)`, clear the list before the 6th request, and assert it is still empty afterwards.
  - Pair scope: (alice, other IP) and (bob, same IP) both sign in. `ALICE@example.com` from the same IP is refused, because the key is case-insensitive.
  - At +61 s, alice signs in.
- **2.10:** for one pending sign-in, 5 invalid codes, then a **valid** code is refused (429) and the user stays a guest. Since the valid code did not sign them in, it was not checked.
  - Another user's pending sign-in is unaffected.
  - At +61 s the same valid code signs in.

### TS5. Audit log (brief item 5). Placeholder names: model `PoolChangeLog`, table `pool_change_logs`.
- **6.1:**
  - Freeze time at 2026-12-07 10:15:30 UTC and set `REMOTE_ADDR=203.0.113.7`.
  - After a valid change, exactly one new row exists, with `user_id` = actor, `miner_id`, old URL, new URL (normalised), `ip_address` 203.0.113.7, and the raw time column equal to `'2026-12-07 10:15:30'`.
  - The test also asserts `config('app.timezone')==='UTC'`.
- **6.2, failure injected at the database layer in both directions.** This holds whether the write uses Eloquent or the query builder.
  - (a) `DB::statement("CREATE TRIGGER t_fail BEFORE INSERT ON pool_change_logs BEGIN SELECT RAISE(ABORT,'injected'); END")`, then a valid PATCH: 5xx, the raw pool URL is unchanged, and the audit count is 0.
  - (b) A `BEFORE UPDATE OF pool_url ON miners` trigger: 5xx and the audit count is 0.
  - `RefreshDatabase` turns the Action's `DB::transaction` into a savepoint, so an Action without a transaction fails (a). Rolling back the test transaction removes the triggers.
  - Control: 6.1, the same request without a trigger, succeeds.
- **6.3:** a dataset of rejected requests: invalid URL, another user's miner, a guest, rate-limited (5 unchanged requests, then the 6th valid one), and an unchanged URL. The audit count stays 0 in every case.
- **6.4:**
  - (a) Route inventory: no PUT, PATCH or DELETE route touches the audit log, and the miner page has no form inside the history block (DOM check).
  - (b) A dataset of attempts, each expected to throw while the raw row stays unchanged:
    - Eloquent `$log->update()`
    - changing an attribute and calling `save()`
    - `$log->delete()`
    - `PoolChangeLog::whereKey()->update()` and `->delete()`
    - `DB::table('pool_change_logs')->update()` and `->delete()`
    - (extra) `truncate()`
  - The query-builder rows need the database triggers from TD4.
- **6.5:**
  - `withServerVariables(['REMOTE_ADDR'=>'198.51.100.20'])` together with `withHeader('X-Forwarded-For','203.0.113.99')` records 198.51.100.20.
  - The same holds for `X-Real-IP`, `Forwarded: for=…` and a list such as `XFF: 203.0.113.99, 10.0.0.1`.
  - If the design trusts a proxy, the control sends from that proxy's IP and expects 203.0.113.99 to be recorded. This proves the trust is narrow, not `'*'`.
- **6.6:**
  - Make 3 changes at T, T+1 min and T+2 min.
  - `assertSeeInOrder` shows the newest first, with time, old URL, new URL and IP.
  - Another miner's entries are absent.
  - Extra: entries with the same timestamp are ordered by id, descending.

### TS6. NFRs (brief item 6)
- **NFR-1a, CSRF:** use the real middleware from TS1.
  - For every non-GET route in `RouteInventory`, send a request without `_token`. Use the correct role: guest, user, or user with confirmed password.
  - Each returns 419. Spot checks confirm the pool URL, the upload disk and the users count are unchanged.
  - Control: POST /miners with the session's token succeeds.
- **NFR-1b, password hashing:** the raw `users.password` is not the plain password. `password_get_info($raw)['algoName']==='argon2id'`, `config('hashing.driver')==='argon2id'` and `Hash::check` passes.
- **NFR-1c, session cookie:** with the file driver (runtime, ADR-15), GET /login sets a session cookie with `isHttpOnly()` true and `getSameSite()==='lax'`.
- **NFR-1d, escaping:**
  - Use the payload `<script>alert("x")</script>"'&` as the user's name and as a miner name.
  - The list, miner page, profile and navigation each `assertDontSee($raw,false)` and `assertSee(e($raw),false)`.
  - An invalid form re-renders old input escaped.
  - A static scan of `resources/views/**/*.blade.php` finds no `{!!` except an allow-list, expected to hold only the 2FA QR SVG.
- **NFR-2, headers:**
  - Every GET HTML route in the inventory sends `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, and either `X-Frame-Options: DENY` or a CSP `frame-ancestors 'none'`.
  - The same headers appear on error responses: 404 (another user's miner), 419 (real CSRF), 429 (pool limit) and 500 (a route registered only in the test that throws).
- **NFR-3, secrets:**
  - `.gitignore` has a `.env` line.
  - `.env.example` has `APP_KEY=` empty and empty or placeholder passwords.
  - A regex scan of the repo, excluding vendor, node_modules, storage and .env, finds no `base64:[A-Za-z0-9+/]{43}=` and no private-key headers in the files present in the test image. Compose files are not in the test image, so the `APP_KEY`-in-compose check runs at the gate (ADR-33).
  - The gate adds a secret scan, run by the security engineer.
- **NFR-4a, personal data:** `Schema::getColumnListing()` for users, miners and the audit table equals a reviewed allow-list. Sessions use the file driver (ADR-15), so no sessions table holds an IP address or user agent.
- **NFR-4b, EXIF:** the B2 fixture (EXIF with GPS) passes through the TS2.4 metadata walk.
- **NFR-4c, log content:** the `LogCapture` helper pushes a Monolog `TestHandler` onto the default channel and the security channel, using `Log::channel(...)->getLogger()->pushHandler()`. It sees everything that reaches Monolog, including exception reports. `Log::spy()` is the fallback, but it sees facade calls only.
  - The scenario: register with password P; a failed sign-in with W; 2FA setup with secret S; confirm with code C1; challenge with C2; a recovery code R; a bad code X; a rejected upload with MARKER; an accepted polyglot; and the forced 500 from 6.2.
  - Serialise all records. None may contain P, W, S, C1, C2, X, any recovery code, MARKER, `<?php`, any session id collected during the run, or the remember token.
  - Control: at least the rejected-upload security record was captured.
  - Separately, `PlatformTest` asserts `zend.exception_ignore_args=1`. Otherwise stack traces could include argument values.
- **NFR-5, security log entries:** each case asserts one record with context `user_id`, `ip`, `route` (route name) and `reason`, with exact values:
  - (a) access to another user's miner, view and change;
  - (b) a 429 on the pool-change endpoint;
  - (c) a rejected upload.
  - Control: the owner's own successful change writes no "denied" record.
- **NFR-6, accessibility:** partial automation through `Dom\HTMLDocument` on every inventory page:
  - Every non-hidden input, select and textarea has a non-empty visible `<label for>` (not `sr-only`).
  - After a failed POST, the field has `aria-invalid="true"` and an `aria-describedby` pointing to an existing element that holds the error text. A `role="alert"` or live-region summary is present.
  - `<html lang="en">`, a non-empty `<title>`, `alt` on every `<img>`, and no positive `tabindex`.
  - Manual remainder, as a checklist: keyboard-only pass through every flow, visible focus, contrast, 200% zoom and 320 px reflow.
  - Optional tools, either one needing your approval:
    - (i) A Lighthouse accessibility audit through the verification agent's Chrome DevTools tooling against localhost. No project install.
    - (ii) Playwright with `@axe-core/playwright`: npm devDependencies plus about 150 MB of Chromium. It would be a second command, outside 8.5's single command.
  - Laravel Dusk is not recommended: it needs Chrome inside the PHP image, a heavy and flaky setup.
- **NFR-7, performance:**
  - Seed 100 miners and 10,000 audit rows with `DB::table()->insert()` in chunks of 1,000. Factories would be too slow.
  - After 1 warm-up, time 5 requests with `hrtime(true)`. The median must be under 500 ms for the list (page 1) and for one miner page with 100 entries. The threshold is the requirement's and is never relaxed.
  - Companion check, deterministic: the query count from `DB::listen` is the same with 1 or 25 miners, and with 1 or 100 entries.
  - Extra: an index starting with `miner_id` exists on the audit table (`Schema::getIndexes`).
- **NFR-8, Docker only:** a README check asserts every documented command starts with `docker` or `git`, with no host `php`, `composer` or `npm`. `PlatformTest` checks GD JPEG, PNG and WebP support and the ini values. The remainder is the gate's fresh-clone run.
- **NFR-9, Pint:** a wrapper test runs `vendor/bin/pint --test` through Symfony `Process` (group `quality`). The gate also runs `docker compose run --rm test vendor/bin/pint --test`.
- **Out-of-scope guard (no outbound calls):** `Http::preventStrayRequests()` is active in every test. A static scan of `app/` forbids `curl_`, `fsockopen`, `stream_socket_client`, `file_get_contents('http` and `Password::uncompromised()`.
- **README review checklist** (proposed task for 9.x; the reviewer ticks each item):
  - Start and test steps were run verbatim on a fresh clone.
  - 2FA setup, challenge and recovery are each explained.
  - Every upload layer (size, header dimensions, decode, re-encode, random name, private disk, controller with nosniff, owner check) has a working code link.
  - Ownership (404), the pool URL rules with examples, the rate limit (5/min/user, 429, every request counts) and the audit log (fields, atomicity, immutability, XFF handling) are each described and linked.
  - The mandated tests 8.1–8.3 are named, with their `--group` commands.
  - No claim contradicts the code.

### TS7. What the design must provide (names here are placeholders taken from structure.md; the API contracts and Components sections above are authoritative)
- **TD1. Classic controller routes, not Livewire actions,** for miner create, pool change, picture upload and picture read. The 429, 419 and 404 statuses and the throttle middleware are HTTP-level. If a Livewire starter kit is chosen for auth and settings, those tests switch to `Livewire::test`, and TS2–TS4 still apply to these four routes.
- **TD2. A named limiter `pool-change`,** keyed by user id. It is route middleware that runs before route-model binding, the policy and validation, so failed requests count. Its response callback logs NFR-5b.
- **TD3. One 404 for another user's miner and for a missing miner,** through a scoped lookup or a policy that calls `abort(404)`. Log NFR-5a only for another user's miner.
- **TD4. A single Action inside `DB::transaction`** writes the pool change and the audit entry. SQLite triggers in the migration forbid UPDATE and DELETE on the audit table, plus an Eloquent guard (6.4). The time is stored in UTC.
- **TD5. Security headers in app middleware** that also covers error responses (headers set only in a web server cannot be tested). Error pages are rendered by the app.
- **TD6. Upload pipeline:**
  1. Size in bytes.
  2. Dimensions from the header via `getimagesize`, **before any decode**.
  3. GD decode from the content; failures and warnings become a validation error, never 500.
  4. Re-encode to one fixed format.
  5. Random name with that format's extension.
  6. Private disk (`serve` false, no `url`); never run `storage:link`.
  7. Delete the old file after the database update commits (7.10).
  - The image needs GD built with JPEG, PNG and WebP. Size `memory_limit` for a 4000×4000 decode (one truecolor copy is about 64 MB).
- **TD7. php.ini in the image:** `upload_max_filesize` ≥ 3M, `post_max_size` ≥ 4M, `zend.exception_ignore_args=On`, and an adequate `memory_limit`.
- **TD8. Fortify 2FA with `confirm` and `confirmPassword` on.** The password rule is `Password::defaults(min 12)`, without `uncompromised()` (it calls the network). Trusted proxies: none by default, or a named list.
- **TD9. Test plumbing:** `phpunit.xml` with forced env, `tests/bootstrap.php` generating a throwaway key, no `config:cache` in the dev or test image, and the base TestCase from TS0.
- **TD10. Factories:** `UserFactory::withTwoFactor()` and `withProfilePicture()`; `MinerFactory` with valid documentation-range values (`stratum+tcp://pool-N.example.com:3333`, 192.0.2.x).
- **TD11. Stable route names and markup conventions:** `id="<field>"`, error element `id="<field>-error"`, `aria-invalid`, `aria-describedby`, `data-miner-row`, plus a deterministic list order.
- **TD12. Placeholder names in this plan:** `miners.index/create/store/show`, `miners.pool.update`, `profile.edit`, `profile.picture.store/show`, disk `profile_pictures`, column `users.profile_picture_path`, table `pool_change_logs` (user_id, miner_id, old_pool_url, new_pool_url, ip_address, created_at).

### TS8. Confirm on scaffold (first test task; each item has its fallback above)
- Which runner the scaffold ships, and the Laravel and Fortify versions.
- The `ValidateCsrfToken` skip hook's name and signature.
- That `UploadedFile::fake()` derives the MIME type from the name.
- That the array session driver emits no cookie, and that the `startNewBrowserRequest()` reset works (the positive control proves it).
- Fortify internals:
  - how it constructs the 2FA provider and engine;
  - the replay cache key and TTL;
  - the TOTP window;
  - the key for the `two-factor` limiter;
  - whether the login throttle uses route middleware (429) or its own limiter (form error);
  - the clock that password confirmation reads;
  - which auth events fire on sign-in.
- That the rate-limiter store expires by Carbon time, so `travel()` works.
- Middleware order on the pool route: auth, then throttle, then bindings.
- GD capabilities via `gd_info()`, and GD's `CREATOR` COM segment.
- Whether the Laravel 12+ local disk has the `serve` option.
- `Dom\HTMLDocument`, `Schema::getIndexes`, and `php artisan test --list-groups` passing through to the runner.

### TS9. Risks and requirements not testable as written (default the tests assert → what would flip it)
1. **8.4** refers to itself, and 9.x, NFR-6 and NFR-8 need human judgement. Default: a mechanical coverage test plus partial checks plus the gate checklist. Rewording: Q1.
2. **7.4 "2 MB" / "4000 × 4000".** Default: 2,097,152 bytes, and reject if width > 4000 **or** height > 4000. A 1000-pixel-area reading would flip it.
3. **5.2 "valid domain name". Decided (ADR-32): LDH labels of 1–63 characters, at most 253 in total, no leading or trailing hyphen, at least 2 labels with an alphabetic TLD, IDN only as `xn--`. Rejected: a trailing dot, unbracketed IPv6, bracketed IPv4, and IPv4 with leading zeros.
4. **5.3 port.** Default: reject `03333` and `+3333`.
5. **5.5 versus TrimStrings. Decided (ADR-16):** `pool_url` and `worker_name` are excluded from TrimStrings, so `" stratum+tcp://h:1 "` is also rejected over HTTP. Inner whitespace, control characters and Unicode spaces are rejected.
6. **4.7 "same URL".** Default: compare the normalised form (scheme lower-cased, trailing `/` dropped). So `STRATUM+TCP://pool.example.com:3333/` counts as unchanged when the current URL is `stratum+tcp://pool.example.com:3333`.
7. **3.6 "letters".** Default: ASCII only. Also `\z` anchoring: `"rig\n01"` is rejected in the unit test.
8. **1.2 email case.** Default: `Alice@example.com` counts as a duplicate of `alice@example.com`. Emails are stored lower-cased, and SQLite's `unique` comparison is case-sensitive otherwise.
9. **1.7 response.** Default: 429. If the design uses Fortify's own limiter, it becomes a form error; the no-auth-events assertion is unchanged.
10. **2.10 "same pending sign-in".** Default: the limit is keyed by the challenged user (the session's `login.id`).
11. **6.4 "application code".** Default: covers both Eloquent and the query builder, which needs the database triggers.
12. **6.5.** Default: no proxy is trusted. If the Docker setup puts nginx in front, the design must name it as trusted, or every audit entry records the proxy's IP.
13. **7.2 versus dangerous names.** Default: a real image named `avatar.php` is accepted and stored as `<random>.<fmt>`. An extension deny-list in the design would mean rewording 7.2.
14. **7.7 static serving** cannot be seen in-process. Partial check plus gate curl.
15. **NFR-3 versus 8.5:** the tests need an app key on a clean checkout. Default: a random key generated at test bootstrap, so none is committed.
16. **NFR-4:** Laravel's default `sessions` table stores `ip_address` and `user_agent`, and password-reset links in the log are bearer secrets. Q5/Q6.
17. **NFR-7** "on the reviewer's machine" is timing-based. Default: in-container, in-process timing plus a query-count bound. Proposed rewording: "measured by the automated feature test inside the container (server time, median of 5 after warm-up)".
18. **Flakiness controls:** the fixed TOTP clock, `freezeTime` in limiter tests, and the timing test's median after warm-up. Any flaky test is reported with run counts, never skipped.
19. **Memory:** decoding 4000×4000 needs about 64 MB or more. The boundary test catches an out-of-memory regression.
20. **Safety:** env values not forced, or a cached config, would make `RefreshDatabase` run against the dev SQLite file. `force="true"` and the TestCase guard prevent that.

### TS8 confirmations (task 3, 2026-12-08)
Verified against `vendor/` in Laravel 13.45.0, Fortify 1.44.0, PHPUnit 12.5.47, google2fa 9.1.0 and PHP 8.4.28. FW = `vendor/laravel/framework/src/Illuminate`, FT = `vendor/laravel/fortify`. Where a fact contradicts TS1 or TS3 above, this section wins.

1. **Runner:** PHPUnit 12.5.47, no Pest.
2. **CSRF:**
   - The web group lists `PreventRequestForgery` (FW/Foundation/Configuration/Middleware.php:552). Its skip hook is `protected function runningUnitTests()` (PreventRequestForgery.php:130-133). `ValidateCsrfToken` is an empty subclass, so binding an instance under that name does nothing.
   - In tests, re-enable CSRF with `TestCase::withRealCsrfProtection()`. It sets the environment to `local` and pins `logging.default` to `null`.
   - `hasValidOrigin()` (:143-160) accepts `Sec-Fetch-Site: same-origin` without a token. RequireCsrfToken overrides it, and task 11 tests it.
3. **Uploads in tests:** `UploadedFile::fake()` derives its MIME type from the file name (FW/Http/Testing/File.php:132-134). A real `UploadedFile` sniffs the content. Security fixtures use `ImageFixtures::upload()`.
4. **Sessions:** the array driver **does** send a session cookie in 13.45 (StartSession.php:292-297). Tests 1.8 and 1.9 use `useFileSessions()` and `startNewBrowserRequest()`.
5. **Fortify internals:**
   - **a. Provider registration.** FT/src/FortifyServiceProvider.php:71-76 registers the provider as a `singleton` that builds Google2FA from the container.
     - Tests bind the fixed clock with `FixedClockGoogle2FA::bindInto($app)`.
     - **Task 6 must register its provider with `bind()` or `singleton()` and resolve `Google2FA` from the container.**
   - **b. Replay check.** The cache key is `fortify.2fa_codes.`.md5(code) with a 60 s TTL, and it stores the current step (FT/src/TwoFactorAuthenticationProvider.php:75-84). This confirms TH15 and ADR-30.
   - **c. Window and step.** The window is ±1 step (Google2FA.php:49), and the clock is `time()`. `verifyKeyNewer()` returns `true` when the old step is null and the matched step (int) otherwise. **Task 6 passes 0 when there is no previous step.**
   - **d. Limiter keys.** Named limiters are keyed `md5(name.key)` (ThrottleRequests.php:134), so stacked limits need different `by()` prefixes.
   - **e. Sign-in throttling.** `throttle:login` is route middleware and answers 429 before the controller runs, so no auth events fire. Fortify's `Lockout` event never fires in this setup, which is why lockouts are logged in the limiter `response()` callbacks.
   - **f. Password confirmation** reads Carbon time (RequirePassword.php:94-99). Tests set `auth.password_confirmed_at` to `now()->unix()`, never `time()`.
   - **g. Events.**
     - Failed sign-in fires only `Illuminate\Auth\Events\Failed`. **Its credentials hold the plain password and the email.**
     - A pending 2FA sign-in fires `TwoFactorAuthenticationChallenged`.
     - A bad code fires `TwoFactorAuthenticationFailed`; a good one fires `ValidTwoFactorAuthenticationCodeProvided`, then `Login`.
     - A recovery code fires `RecoveryCodeReplaced($user, $code)`. **This carries the code.**
     - Settings changes fire `TwoFactorAuthenticationEnabled`, `TwoFactorAuthenticationConfirmed`, `TwoFactorAuthenticationDisabled` and `RecoveryCodesGenerated`.
     - **NFR-11 logging never serialises the `Failed` or `RecoveryCodeReplaced` payloads.**
6. **Rate limiters** follow Carbon time (FW/Cache/RateLimiter.php:148-166), so `travel()` works with both the array and database stores.
7. **Middleware order** after priority sorting is auth, then throttle, then bindings, then can (FW/Foundation/Http/Kernel.php:103-115).
8. **GD:**
   - JPEG output carries a `CREATOR: gd-jpeg v1.0` COM segment.
   - PNG output has only IHDR, pHYs, IDAT and IEND.
   - WebP output is the simple lossy `VP8 ` format.
9. **Local disk `serve => true`** registers both `GET storage/{path}` and `PUT storage/{path}` (FilesystemServiceProvider.php:83-139). Setting `serve => false` removes both.
10. **Tooling:** `Dom\HTMLDocument` is available on PHP 8.4. `Schema::getIndexes` lists composite index columns. `--group` and `--list-groups` pass through `php artisan test`.

**Harness findings:**
- **F1, isolation.** `<env force="true">` sets only `putenv()` and `$_ENV`, but Laravel reads `$_SERVER` first. phpunit.xml therefore also has matching `<server>` entries. A nested-process test proves that container variables cannot override them.
- **F3, the `.env` warning.** The TestCase points Dotenv at `/dev/null`. Unit tests use `ImageInspector::decode()` instead of `@`-suppressed GD calls, because Collision prints suppressed warnings.
- **F4, stray processes.** `Process::preventStrayProcesses()` needs `Process::fake([])`. The base TestCase does both.
- **F5, logging outside `testing`.** `LOG_CHANNEL=null` maps to the null channel only under unit tests. Outside `testing`, an unknown channel falls back to the emergency logger, which writes `storage/logs/laravel.log`.
- **F6, the `security` log channel.** It must be silenceable in tests: phpunit.xml forces it to a null or in-memory handler, and LogCapture still captures its records.

### Shared harness API (task 11a, 2026-12-08)
**On `Tests\TestCase`:**
- `startNewBrowserRequest()` is the narrow reset: guards, `auth.driver`, session drivers and `session.store`.
- `freshBrowser()` does the full reset: the narrow one, plus `redirect`, the ResponseFactory and route controller caches. Use it between simulated browsers whenever flashed data, Fortify controllers or password.confirm are involved.
- `flashedErrors()` returns `array<string, list<string>>`; call it once per request.
- Also: `useFileSessions()` and `withRealCsrfProtection()`.

**On the `Tests\Support\TwoFactorHelpers` trait:**
- `useFixedTwoFactorClock($at)` returns a FixedClockGoogle2FA bound into the provider.
- `enableTwoFactorFor($user, $confirmed = true)`
- `startTwoFactorLogin($user, $password, $ip)`
- `withPendingTwoFactorLogin($user, $remember)`
- `postTwoFactorChallenge($data, $ip)`
- `actingWithRecentPassword($user)`

Note: `withServerVariables()` *replaces* the server variables; it does not merge them.

`RouteInventory::NON_HTML_GET_ROUTES` lists `health`, `password.confirmation`, `profile-pictures.show`, `two-factor.qr-code`, `two-factor.recovery-codes` and `two-factor.secret-key`.

### Traceability table
Prefixes: F = `tests/Feature/`, U = `tests/Unit/`. "Partial" means automated, plus the manual remainder named in the row.

| Criterion | Level | File | Test(s) | Auto |
|---|---|---|---|---|
| 1.1 | Feature | F/Auth/RegistrationTest | test_1_1_registers_and_signs_in_new_user | full |
| 1.2 | Feature | F/Auth/RegistrationTest | test_1_2_rejects_registered_email_and_creates_no_account; test_1_2_rejects_email_differing_only_in_case | full |
| 1.3 | Feature | F/Auth/RegistrationTest | test_1_3_rejects_password_shorter_than_12_characters (11 rejected, 12 accepted) | full |
| 1.4 | Feature | F/Auth/RegistrationTest | test_1_4_rejects_mismatched_confirmation | full |
| 1.5 | Feature | F/Auth/SignInTest | test_1_5_user_without_2fa_signs_in | full |
| 1.6 | Feature | F/Auth/SignInTest | test_1_6_wrong_password_and_unknown_email_get_identical_error | full |
| 1.7 | Feature | F/Auth/SignInThrottleTest | test_1_7_sixth_attempt_refused_without_checking_password; test_1_7_limit_is_per_email_and_ip_pair; test_1_7_allowed_again_after_one_minute | full |
| 1.8 | Feature | F/Auth/SessionLifecycleTest | test_1_8_sign_in_issues_new_session_id (control: a failed sign-in keeps the id) | full |
| 1.9 | Feature | F/Auth/SessionLifecycleTest | test_1_9_old_session_cookie_grants_no_access_after_sign_out (control: the cookie works before sign-out) | full |
| 1.10 | Feature | F/Auth/GuestAccessTest (as built, task 11b) | test_1_10_guest_redirected_to_sign_in_from_every_protected_page; test_1_10_guest_redirected_to_sign_in_from_every_protected_non_page_route | full |
| 2.1 | Feature | F/TwoFactor/TwoFactorSetupTest | test_2_1_setup_shows_qr_code_and_matching_secret_text | full |
| 2.2 | Feature | F/TwoFactor/TwoFactorSetupTest | test_2_2_valid_code_enables_2fa | full |
| 2.3 | Feature | F/TwoFactor/TwoFactorSetupTest | test_2_3_invalid_code_keeps_2fa_disabled_and_shows_error | full |
| 2.4 | Feature | F/TwoFactor/TwoFactorSetupTest | test_2_4_recovery_codes_shown_after_enabling | full |
| 2.5 | Feature | F/TwoFactor/TwoFactorChallengeTest | test_2_5_password_alone_leads_to_challenge_not_sign_in | full |
| 2.6 | Feature | F/TwoFactor/TwoFactorChallengeTest | test_2_6_pending_sign_in_cannot_open_protected_pages | full |
| 2.7 | Feature | F/TwoFactor/TwoFactorChallengeTest | test_2_7_invalid_totp_or_recovery_code_refused | full |
| 2.8 | Feature | F/TwoFactor/TwoFactorChallengeTest | test_2_8_reused_totp_code_refused | full |
| 2.9 | Feature | F/TwoFactor/TwoFactorChallengeTest | test_2_9_recovery_code_is_single_use | full |
| 2.10 | Feature | F/TwoFactor/TwoFactorChallengeTest | test_2_10_sixth_challenge_attempt_refused_until_minute_passes | full |
| 2.11 | Feature | F/TwoFactor/TwoFactorSetupTest | test_2_11_disable_requires_password_confirmation; test_2_11_regenerate_codes_requires_password_confirmation | full |
| 2.12 | Feature | F/TwoFactor/TwoFactorSetupTest | test_2_12_secret_and_recovery_codes_encrypted_at_rest | full |
| 3.1 | Feature | F/Miners/CreateMinerTest | test_3_1_creates_miner_and_lists_it | full |
| 3.2 | Feature | F/Miners/CreateMinerTest | test_3_2_owner_comes_from_session_not_request | full |
| 3.3 | Feature | F/Miners/CreateMinerTest | test_3_3_rejects_empty_or_overlong_name (empty, whitespace only, 101 characters; 100 accepted) | full |
| 3.4 | Feature | F/Miners/CreateMinerTest | test_3_4_rejects_invalid_ip_address (IPv4 and IPv6 accepted as control) | full |
| 3.5 | Feature | F/Miners/CreateMinerTest | test_3_5_rejects_invalid_pool_url | full |
| 3.6 | Feature | F/Miners/CreateMinerTest | test_3_6_rejects_invalid_worker_name (64 characters accepted, 65 rejected, charset cases) | full |
| 3.7 | Feature | F/Miners/MinerListTest | test_3_7_lists_only_own_miners | full |
| 3.8 | Feature | F/Miners/MinerListTest | test_3_8_empty_state_links_to_add_miner | full |
| 3.9 | Feature | F/Miners/MinerListTest | test_3_9_paginates_in_pages_of_25 (26 split 25+1; 25 means no page 2) | full |
| 4.1 | Feature | F/Miners/ChangePoolUrlTest | test_4_1_owner_changes_pool_url_and_is_told | full |
| 4.2 | Feature | F/Miners/MinerOwnershipTest | test_4_2_foreign_miner_gets_same_404_as_missing_one (view and change; same status and body) | full |
| 4.3 | Feature | F/Miners/MinerOwnershipTest | test_4_3_foreign_pool_change_leaves_miner_unchanged | full |
| 4.4 | Feature | F/Miners/ChangePoolUrlTest | test_4_4_guest_redirected_and_miner_unchanged | full |
| 4.5 | Feature | F/Miners/ChangePoolUrlTest | test_4_5_only_pool_url_changes | full |
| 4.6 | Feature | F/Miners/ChangePoolUrlTest | test_4_6_invalid_pool_url_rejected_and_current_kept | full |
| 4.7 | Feature | F/Miners/ChangePoolUrlTest | test_4_7_same_pool_url_reports_no_change | full |
| 4.8 | Feature | F/Miners/PoolChangeRateLimitTest | test_4_8_sixth_request_gets_429_and_changes_nothing; test_4_8_failed_and_foreign_requests_count; test_4_8_limit_is_per_user_and_lifts_after_a_minute | full |
| 5.1 | Unit + Feature | U/Rules/StratumPoolUrlTest; F/Miners/CreateMinerTest | test_5_1_accepts_only_stratum_tcp_and_ssl_any_case; test_5_1_stores_scheme_in_lower_case | full |
| 5.2 | Unit | U/Rules/StratumPoolUrlTest | test_5_2_rejects_missing_or_invalid_host | full |
| 5.3 | Unit | U/Rules/StratumPoolUrlTest | test_5_3_rejects_missing_or_out_of_range_port | full |
| 5.4 | Unit | U/Rules/StratumPoolUrlTest | test_5_4_rejects_credentials_path_query_and_fragment; test_5_requirement_examples | full |
| 5.5 | Unit | U/Rules/StratumPoolUrlTest | test_5_5_rejects_whitespace_control_characters_and_over_255_characters (255 accepted) | full |
| 5.6 | Feature | F/Miners/CreateMinerTest; F/Miners/ChangePoolUrlTest | test_5_6_create_applies_every_pool_url_case; test_5_6_change_applies_every_pool_url_case (shared PoolUrlCases) | full |
| 6.1 | Feature | F/Audit/PoolChangeAuditTest | test_6_1_saved_change_writes_one_complete_entry | full |
| 6.2 | Feature | F/Audit/PoolChangeAuditTest | test_6_2_failed_audit_insert_rolls_back_pool_change; test_6_2_failed_pool_update_writes_no_audit_entry | full |
| 6.3 | Feature | F/Audit/PoolChangeAuditTest | test_6_3_rejected_change_writes_no_entry (5 rejection kinds) | full |
| 6.4 | Feature | F/Audit/AuditImmutabilityTest | test_6_4_no_route_edits_or_deletes_entries; test_6_4_update_or_delete_through_code_fails | full |
| 6.5 | Feature | F/Audit/PoolChangeAuditTest | test_6_5_untrusted_forwarded_headers_ignored (+ trusted-proxy control if configured) | full |
| 6.6 | Feature | F/Audit/PoolChangeAuditTest | test_6_6_owner_sees_history_newest_first | full |
| 7.1 | Feature | F/Profile/ProfilePictureUploadTest | test_7_1_allowed_image_saved_and_shown (JPEG, PNG, WebP; 2 MiB and 4000×4000 boundaries; profile page and navigation) | full |
| 7.2 | Feature | F/Profile/ProfilePictureUploadTest | test_7_2_type_decided_by_content_not_name_or_client_type (B5, A3) | full |
| 7.3 | Feature | F/Profile/ProfilePictureUploadTest | test_7_3_undecodable_file_rejected_and_nothing_stored (A1–A7) | full |
| 7.4 | Feature | F/Profile/ProfilePictureUploadTest | test_7_4_oversize_file_or_dimensions_rejected_and_nothing_stored (C1–C5) | full |
| 7.5 | Feature | F/Profile/ProfilePictureUploadTest | test_7_5_stored_copy_is_reencoded_without_hidden_data (B1–B4) | full |
| 7.6 | Feature | F/Profile/ProfilePictureUploadTest | test_7_6_stored_name_is_random_with_encoded_format_extension | full |
| 7.7 | Feature + gate | F/Profile/ProfilePictureAccessTest | test_7_7_pictures_stored_outside_public_directory | partial: gate curl of `/storage/<name>` against the running container |
| 7.8 | Feature | F/Profile/ProfilePictureAccessTest | test_7_8_own_picture_served_with_image_type_and_nosniff | full |
| 7.9 | Feature | F/Profile/ProfilePictureAccessTest | test_7_9_other_users_picture_returns_404 (control: the owner gets 200) | full |
| 7.10 | Feature | F/Profile/ProfilePictureUploadTest | test_7_10_new_upload_deletes_previous_file; (extra) test_7_10_rejected_upload_keeps_current_picture | full |
| 8.1 | Feature | F/Miners/MinerOwnershipTest | test_8_1_user_cannot_change_another_users_miner (standalone: 404, raw pool URL unchanged, audit count 0) | full |
| 8.2 | Feature | F/Profile/ProfilePictureUploadTest | test_8_2_php_script_renamed_to_jpg_rejected_and_nothing_stored (standalone, A1) | full |
| 8.3 | Feature | F/Profile/ProfilePictureUploadTest | test_8_3_real_image_with_embedded_php_is_rejected (standalone, B1 named `photo.jpg`); test_8_3_payload_hidden_from_the_scan_is_neutralised (standalone, B6 `zTXt`: re-encoded, server name, no MARKER) | full |
| 7.11 | Feature | F/Profile/ProfilePictureUploadTest | test_7_11_php_extension_names_rejected_even_for_real_images (`photo.php`, `photo.PHP`, `x.phtml`, `x.phar`, `../../public/x.php`) | full |
| 7.12 | Feature | F/Profile/ProfilePictureUploadTest | test_7_12_php_code_in_bytes_rejected_even_for_valid_jpg (B1–B4, B3b, any case `<?PhP`, `__HALT_COMPILER`) | full |
| 8.4 | In-suite meta + gate | F/Meta/CriteriaCoverageTest | test_8_4_every_criterion_has_a_tagged_test (committed `tests/criteria.txt` against `#[Group('req-…')]` in tests/); the gate re-checks with `--list-groups` | partial: whether each test truly proves its criterion is a review task |
| 8.5 | In-suite meta + gate | F/Meta/TestEnvironmentTest | test_8_5_suite_is_self_contained (forced env, in-memory DB, generated key, no Vite) | partial: gate fresh-clone run of the README command |
| 9.1 | In-suite meta | F/Meta/ReadmeTest | test_9_1_readme_has_docker_only_start_and_test_steps (the command matches the compose service) | partial: review checklist |
| 9.2 | In-suite meta | F/Meta/ReadmeTest | test_9_2_readme_covers_2fa_setup_challenge_and_recovery_codes | partial: review checklist |
| 9.3 | In-suite meta | F/Meta/ReadmeTest | test_9_3_readme_links_each_upload_layer_to_existing_code (links and line anchors resolve) | partial: review checklist |
| 9.4 | In-suite meta | F/Meta/ReadmeTest | test_9_4_readme_links_ownership_pool_rules_rate_limit_audit_to_existing_code | partial: review checklist |
| NFR-1a CSRF | Feature | F/Security/CsrfProtectionTest | test_nfr1_every_state_changing_route_requires_csrf_token (+ valid-token control) | full |
| NFR-1b hashing | Feature | F/Security/PasswordHashingTest (as built, task 11c) | test_nfr1_password_hashed_with_argon2id; test_nfr1_password_longer_than_72_bytes_checked_in_full | full |
| NFR-1c cookie | Feature | F/Security/SessionCookieTest (as built, task 11c) | test_nfr1_session_cookie_httponly_samesite_lax (+ after sign-in/registration, array driver) | full |
| NFR-1d escaping | Feature | F/Security/OutputEscapingTest | test_nfr1_user_text_is_escaped_everywhere; test_nfr1_views_contain_no_unescaped_echo_of_user_data | full |
| NFR-2a nosniff | Feature | F/Security/SecurityHeadersTest | test_nfr2_every_html_response_sends_security_headers (pages + 404/419/429/500) | full |
| NFR-2b referrer | Feature | F/Security/SecurityHeadersTest | (same test, referrer assertion) | full |
| NFR-2c framing | Feature | F/Security/SecurityHeadersTest | (same test, framing assertion) | full |
| NFR-3 | In-suite meta + gate | F/Meta/RepositoryHygieneTest | test_nfr3_env_ignored_and_example_has_placeholders_only; test_nfr3_no_app_key_or_credentials_in_repository | full in-suite; gate adds a secret scan |
| NFR-4a data | Feature | F/Privacy/DataInventoryTest | test_nfr4_tables_hold_only_listed_personal_data | full |
| NFR-4b EXIF | Feature | F/Profile/ProfilePictureUploadTest | test_nfr4_stored_picture_has_no_exif (B2 with GPS) | full |
| NFR-4c logs | Feature | F/Privacy/LogHygieneTest | test_nfr4_logs_hold_no_secrets_codes_session_ids_or_upload_bytes | full |
| NFR-5a | Feature | F/Security/SecurityEventLogTest | test_nfr5_foreign_miner_access_logged | full |
| NFR-5b | Feature | F/Security/SecurityEventLogTest | test_nfr5_pool_change_rate_limit_logged | full |
| NFR-5c | Feature | F/Security/SecurityEventLogTest | test_nfr5_rejected_upload_logged | full |
| NFR-6 | Feature + manual | F/Accessibility/AccessibleMarkupTest | test_nfr6_every_input_has_visible_label; test_nfr6_errors_announced_and_linked_to_field; test_nfr6_pages_have_lang_title_and_alt_text | partial: keyboard, focus, contrast, zoom checklist (+ optional Lighthouse or axe) |
| NFR-7 | Feature | F/Performance/PageLoadTest | test_nfr7_list_and_miner_page_median_under_500ms; test_nfr7_query_count_independent_of_data_size | partial: in-process server time, not browser time |
| NFR-8 | In-suite meta + gate | F/Meta/ReadmeTest; F/Meta/PlatformTest | test_nfr8_documented_commands_need_only_docker; test_nfr8_container_has_required_extensions_and_ini | partial: gate fresh-clone run |
| NFR-9 | In-suite meta + gate | F/Meta/CodeStyleTest | test_nfr9_code_passes_pint | full (+ gate command) |
| OOS no outbound calls | Feature (all) + static | tests/TestCase.php; F/Security/NoOutboundCallsTest | `Http::preventStrayRequests()` in every test; test_app_code_makes_no_network_calls | full for the HTTP client; static scan for raw sockets |
| (extra) | Unit/Feature | U/Support/ImageFixturesTest; F/Security/RouteInventoryTest; F/Meta/PlatformTest | fixture self-checks; test_route_table_matches_reviewed_inventory; GD and ini checks | support |

Count check: R1 10, R2 12, R3 9, R4 8, R5 6, R6 6, R7 10, R8 5, R9 4 = 70 rows, plus 16 NFR clause rows and 1 out-of-scope row.

### Traceability for Requirement 10, NFR-10 to NFR-12 and the NFR-1 amendment (re-approved 2026-12-07)
| Criterion | Level | File | Test(s) |
|---|---|---|---|
| 10.1 | In-suite + gate | F/Meta/RepositoryHygieneTest; gate | test_10_1_env_example_has_safe_runtime_defaults (`Dotenv::parse`: APP_DEBUG=false, CACHE_STORE=database, SESSION_DRIVER=file, APP_KEY empty); gate: `docker compose config` shows the same values and no APP_KEY |
| 10.2 | Feature | F/Security/ErrorPageTest | test_10_2_unhandled_exception_shows_generic_page (test-only route throws a marker message with debug off: 500, marker absent, no path or SQL) |
| 10.3 | Feature | F/TwoFactor/TotpReplayTest | test_10_3_current_step_code_replay_refused; test_10_3_next_step_code_replay_refused_in_same_and_next_step; test_10_3_later_step_accepted (fixed-clock engine) |
| 10.4 | Feature | F/TwoFactor/TwoFactorChallengeTest | test_10_4_hourly_cap_of_20_invalid_codes (travel between minutes; the 21st with a valid code is refused) |
| 10.5 | Feature | F/Auth/SignInThrottleTest | test_10_5_per_ip_cap_across_emails (21st attempt from one IP with a new email is refused without checking the password) |
| 10.6 | Feature | F/Profile/ProfilePictureUploadTest | test_10_6_eleventh_upload_in_a_minute_gets_429_and_stores_nothing |
| 10.7 | Feature | F/Profile/ProfilePictureAccessTest | test_10_7_picture_response_sends_csp_sandbox_disposition_cache_and_corp |
| 10.8 | Feature | F/Security/RouteInventoryTest | test_10_8_no_unspecified_account_routes (no password reset, verification, profile/password update, passkeys, account deletion) |
| 10.9 | Feature | F/Auth/RegistrationTest | test_10_9_common_password_rejected_without_network (`Http::preventStrayRequests`) |
| 10.10 | Feature | F/Miners/CreateMinerTest; F/Auth/RegistrationTest | test_10_10_names_with_control_or_bidi_characters_rejected |
| NFR-1 (Argon2id amendment) | Feature | F/Auth/RegistrationTest | test_nfr1_password_hashed_with_argon2id; test_nfr1_password_longer_than_72_bytes_checked_in_full |
| NFR-10 | Feature | F/Security/SecurityHeadersTest | test_nfr10_csp_without_unsafe_inline_and_no_store_for_signed_in; test_nfr10_pages_load_no_cross_origin_resources (DOM scan of src/href) |
| NFR-11 | Feature | F/Security/SecurityEventLogTest | test_nfr11_auth_events_logged_without_secrets (each event in the list, plus a negative check on the unknown-account email) |
| NFR-12 | Gate | gate checklist | `docker compose config` checks (127.0.0.1, non-root, no privileged mode or docker.sock), digest-pinned `FROM`, lockfiles present, no `curl \| sh` |

### Notes from the architect for the test owner
- CSRF is off under tests (`PreventRequestForgery`). For the 419 and guest-redirect tests, re-enable it as described in TS1, or set `$this->app['env'] = 'local'` first.
- The replay guard also records the code used to confirm 2FA setup. Advance the fixed clock one step before signing in with a new code.
- Use `RefreshDatabase`, not `DatabaseTruncation`: the audit triggers block DELETE.
- Assert 404 parity with debug on and off, for both HTML and JSON.
- Prove 4.8 counts a non-owner 404: send 5 such requests, then an owner request, which must get 429.
- Test NFR-2 headers on an unknown URL and on the 419 and 429 pages.
- Put NFR-7 in a separate `performance` group, seeded by PerformanceSeeder.

## Deployment and operations
Scope: local runs only (developer and reviewer), plus an optional CI job. There is no cloud hosting, no shared environment and no cost. Source: devops plan consult, 2026-12-07. **[fetched]** means checked against a source that day; **[memory]** means verify during implementation.

### Topology
```
browser ──http──> 127.0.0.1:8000 ──> [web] nginx-unprivileged :8080   (static files from public/ only)
                                         │ FastCGI, fixed script public/index.php
                                         v
                                      [app] php-fpm 8.4 :9000 (non-root, internal network, no egress)
                                         │
                                  named volume app-data -> /var/www/html/storage
                                  (SQLite DB, profile pictures, app key, sessions, framework cache)

[test] same code + dev deps, network_mode none, NO data volume  -> php artisan test
```

### Files to add (owner: devops unless noted)
| Path | Purpose |
|---|---|
| `Dockerfile` | Multi-stage build: `php-base` → `vendor` (composer `--no-dev`) → `assets` (Node: `npm ci && npm run build`, then delete `*.php` from its copy of `public/`) → `app` (FPM runtime, non-root, code root-owned and read-only to PHP) → `test` (app plus dev dependencies, CMD `php artisan test`) → `web` (nginx-unprivileged plus static `public/` only) |
| `docker-compose.yml` | Reviewer and CI path: services `app`, `web`, `test` (profile `test`); volume `app-data`; networks `frontend` and `backend` (internal); fixed project name `miner-management` |
| `docker-compose.dev.yml` | Explicit dev overlay. Never named `docker-compose.override.yml`, which would load automatically and break the clean-checkout run. Bind-mounts the source into `app` and `test`, `./public:ro` into `web`, sets `APP_ENV=local`/`APP_DEBUG=true`, mounts `docker/php/dev.ini`, and gives `app` egress for composer. |
| `docker/nginx/default.conf` | Server block below: fixed script, 404 for `*.php`, dotfiles and `/storage/`, upload ceiling, access log with no query strings |
| `docker/php/app.ini` | Becomes `conf.d/zz-app.ini` (CLI and FPM): limits, opcache, `expose_php=Off`, `display_errors=Off`, `zend.exception_ignore_args=On` |
| `docker/php/dev.ini` | Dev only: `opcache.validate_timestamps=1`, `opcache.revalidate_freq=0` |
| `docker/php/fpm-pool.conf` | Becomes `php-fpm.d/zz-app.conf`: small `pm` settings, FPM access log off (nginx logs requests) |
| `docker/entrypoint.sh` | Idempotent bootstrap below. LF line endings; copied with `--chmod=0755`. |
| `.dockerignore`, `.gitattributes`, `.gitignore`, `.env.example` | Lists below |
| Owned by backend | `config/app.php` (`APP_KEY_FILE`), `config/logging.php` (`security` channel), `config/filesystems.php` (`local.serve=false`, `profile_pictures` disk), SecurityHeaders middleware |
| Owned by test | `phpunit.xml` (`force="true"`), `tests/TestCase.php` (database guard) |
| Optional, owned by cicd | `.github/workflows/ci.yml` (decided at the tasks phase) |

### Image (illustrative; validated during implementation)
```dockerfile
# syntax=docker/dockerfile:1
ARG PHP_IMAGE=php:8.4.28-fpm-trixie@sha256:<index-digest>          # 8.4.28 is current [fetched]
ARG COMPOSER_IMAGE=composer:2.<minor>@sha256:<index-digest>
ARG NODE_IMAGE=node:24-trixie-slim@sha256:<index-digest>            # tag to verify
ARG NGINX_IMAGE=nginx/nginx-unprivileged:1.30-alpine@sha256:<index-digest>   # nginxinc/ is archived [fetched]
# resolve each with: docker buildx imagetools inspect <tag>   (use the top-level index digest, which keeps arm64 reviewers working)

FROM ${COMPOSER_IMAGE} AS composer

FROM ${PHP_IMAGE} AS php-base
ARG UID=1000
ARG GID=1000
RUN set -eux; apt-get update; \
    apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev libwebp-dev unzip; \
    docker-php-ext-configure gd --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" gd; \
    rm -rf /var/lib/apt/lists/*; \
    php -r 'exit((imagetypes() & (IMG_JPG|IMG_PNG|IMG_WEBP)) === (IMG_JPG|IMG_PNG|IMG_WEBP) ? 0 : 1);'; \
    php -r 'exit(defined("PASSWORD_ARGON2ID") ? 0 : 1);'; \
    groupadd -g "$GID" app; useradd -u "$UID" -g app -M -s /usr/sbin/nologin app
COPY --from=composer /usr/bin/composer /usr/bin/composer
ENV COMPOSER_HOME=/tmp/composer
COPY docker/php/app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-app.conf
WORKDIR /var/www/html

FROM php-base AS vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload --optimize --no-dev && composer check-platform-reqs --no-dev

FROM ${NODE_IMAGE} AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY --from=vendor /var/www/html ./        # views + vendor views scanned by Tailwind
RUN npm run build && find public -name '*.php' -delete

FROM php-base AS app
COPY --from=vendor /var/www/html /var/www/html          # root-owned: code is read-only to "app"
COPY --from=assets /app/public/build /var/www/html/public/build
RUN mkdir -p storage/app/private storage/database storage/framework/cache/data \
             storage/framework/sessions storage/framework/views storage/logs \
 && chown -R app:app storage bootstrap/cache
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/app-entrypoint
USER app
ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]

FROM app AS test
USER root
RUN composer install --no-interaction --no-progress --prefer-dist && chown -R app:app bootstrap/cache
USER app
CMD ["php", "artisan", "test"]

FROM ${NGINX_IMAGE} AS web
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=assets /app/public /var/www/html/public       # static files only, no *.php
```
- **Extensions:** the official image already ships pdo_sqlite, mbstring, fileinfo, sodium, openssl, dom and the other Laravel requirements [memory], and OPcache is enabled [fetched]. The Dockerfile adds only GD with JPEG and WebP; PNG support is built in. No freetype, because the QR code is SVG.
- **Build checks:** `composer check-platform-reqs` and the `imagetypes()` line make the build fail if an extension or image format is missing.

### nginx server block (illustrative)
```nginx
map $uri $log_uri  { ~^/reset-password/ /reset-password/[redacted]; default $uri; }
map $uri $loggable { /up 0; default 1; }
log_format app '$remote_addr [$time_local] "$request_method $log_uri" $status $body_bytes_sent $request_time';

server {
    listen 8080;
    root /var/www/html/public;
    server_tokens off;
    client_max_body_size 12m;
    access_log /dev/stdout app if=$loggable;      # $uri: no query strings

    location / {                                    # real files under public/ only (Vite build, favicon, robots)
        try_files $uri @app;
        add_header X-Content-Type-Options nosniff always;
        add_header X-Frame-Options DENY always;
        add_header Referrer-Policy strict-origin-when-cross-origin always;
    }
    location @app {                                 # the ONLY path to PHP; the URL never picks the script
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /var/www/html/public/index.php;
        fastcgi_param SCRIPT_NAME     /index.php;
        fastcgi_param DOCUMENT_ROOT   /var/www/html/public;
        fastcgi_pass app:9000;
        fastcgi_hide_header X-Powered-By;
    }
    location ~* \.(php|phar|phtml)(/|$) { return 404; }
    location ~ /\.(?!well-known/)       { return 404; }
    location ^~ /storage/               { return 404; }
}
```
- When `try_files` falls back to `@app`, the response takes `@app`'s header settings, which are none. Laravel's headers are therefore never duplicated.
- No `real_ip` and no TrustProxies: the audit IP is nginx's TCP peer. On Docker Desktop that is the Docker gateway address, not 127.0.0.1. This is expected, and the README says so.

### Compose (illustrative)
```yaml
name: miner-management
x-build: &build { context: . }
x-logging: &logging { driver: json-file, options: { max-size: "10m", max-file: "3" } }
services:
  app:
    build: { <<: *build, target: app }
    image: miner-management-app:local
    environment:
      APP_ENV: production
      APP_DEBUG: "false"
      APP_URL: http://localhost:${APP_PORT:-8000}
      APP_KEY_FILE: /var/www/html/storage/app.key
      LOG_CHANNEL: stderr
      LOG_LEVEL: info
      DB_CONNECTION: sqlite
      DB_DATABASE: /var/www/html/storage/database/database.sqlite
      SESSION_DRIVER: file
      CACHE_STORE: database
      QUEUE_CONNECTION: sync
      MAIL_MAILER: log
      FILESYSTEM_DISK: local
    volumes: [ "app-data:/var/www/html/storage" ]
    networks: [ backend ]
    cap_drop: [ ALL ]
    security_opt: [ "no-new-privileges:true" ]
    logging: *logging
    healthcheck:
      test: ["CMD", "php", "-r", "exit(@fsockopen('127.0.0.1', 9000) ? 0 : 1);"]
      interval: 10s
      timeout: 3s
      retries: 6
      start_period: 30s
  web:
    build: { <<: *build, target: web }
    image: miner-management-web:local
    ports: [ "127.0.0.1:${APP_PORT:-8000}:8080" ]
    depends_on: { app: { condition: service_healthy } }
    networks: [ frontend, backend ]
    read_only: true
    tmpfs: [ /tmp ]                       # nginx-unprivileged temp and pid paths [memory: verify]
    cap_drop: [ ALL ]
    security_opt: [ "no-new-privileges:true" ]
    logging: *logging
    healthcheck:
      test: ["CMD", "wget", "-q", "-O", "/dev/null", "http://127.0.0.1:8080/up"]
      interval: 10s
      timeout: 3s
      retries: 6
  test:
    build: { <<: *build, target: test }
    image: miner-management-test:local
    profiles: [ test ]
    network_mode: none                    # tests reach no network and no app data
    environment: { APP_KEY_FILE: /var/www/html/storage/app.key }   # ephemeral key in the container layer
volumes: { app-data: {} }
networks: { frontend: {}, backend: { internal: true } }
```
- **Optional hardening:** `read_only: true` on `app` (with `tmpfs: /tmp` for uploads). Keep it only if the smoke test and the suite pass with it.
- **Precedence:** real environment variables beat `.env` inside containers (Laravel uses an immutable Dotenv), so the compose values above win. Compose itself interpolates only `APP_PORT`.

### Entrypoint (illustrative)
```sh
#!/bin/sh
# Runs as the non-root "app" user on every start. Idempotent.
set -eu
S=/var/www/html/storage
mkdir -p "$S/app/private" "$S/database" "$S/framework/cache/data" "$S/framework/sessions" "$S/framework/views" "$S/logs"

# App key: create once, never overwrite; atomic if two containers start at once.
if [ -n "${APP_KEY_FILE:-}" ] && [ ! -s "$APP_KEY_FILE" ]; then
  tmp="$(mktemp "$APP_KEY_FILE.XXXXXX")"            # 0600
  php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;' > "$tmp"
  ln "$tmp" "$APP_KEY_FILE" 2>/dev/null || true      # hard link fails if the file already exists
  rm -f "$tmp"
fi

if [ "${1:-}" = "php-fpm" ]; then                    # server start only; never for tests or tools
  [ -e "$DB_DATABASE" ] || : > "$DB_DATABASE"
  php artisan migrate --force --no-interaction
  php artisan view:clear --no-interaction
fi
exec "$@"
```
- **config/app.php (backend):** `'key' => ($f = env('APP_KEY_FILE')) && is_readable($f) ? trim(file_get_contents($f)) : env('APP_KEY'),`
- **Never in containers:**
  - `key:generate`: it replaces an existing key, and old 2FA secrets become unreadable.
  - `config:cache`: it bypasses phpunit's env and bakes values into a file.
  - `storage:link`.

### Commands
Reviewer (clean checkout; Docker Desktop or Docker Engine with Compose v2):
```
git clone <repo-url> miner-management && cd miner-management
docker compose up --build --wait        # builds, creates key + DB, waits until healthy -> http://localhost:8000
docker compose run --rm --build test    # full suite: in-memory SQLite, no network, no access to app data
```
- The test command works whether or not the first command ran.
- The first build needs internet for Docker Hub, Packagist and npm. Estimate: 3–6 minutes, not measured.
- If port 8000 is taken: `APP_PORT=8080 docker compose up --build --wait` (in PowerShell, set `$env:APP_PORT=8080` first).

Tools:
```
docker compose run --rm test vendor/bin/pint --test           # NFR-9
docker compose run --rm app php artisan <command>             # artisan against the app's data
docker compose logs -f app                                    # app log incl. security events
docker compose down        # stop, keep data
docker compose down -v     # stop and delete DB, uploads and app key together
```

Developer (Windows, PowerShell):
```
$env:COMPOSE_FILE = "docker-compose.yml;docker-compose.dev.yml"   # ';' separator on Windows [memory]
docker compose build
docker compose run --rm app composer install        # vendor/ on the host for the IDE
npm ci; npm run dev                                 # host Node 24; Vite writes public/hot
docker compose up -d
docker compose run --rm test                        # runs against the working tree
```

### Test isolation
- `phpunit.xml` sets `force="true"` on `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=array`, `HASH_DRIVER=argon2id` and low-cost Argon values (`ARGON_MEMORY=1024`, `ARGON_TIME=1`, `ARGON_THREADS=1`), with `LOG_CHANNEL=null` suggested.
  - Without `force`, compose env vars beat phpunit's [fetched]. `RefreshDatabase` could then wipe a real database.
  - **Correction (task 3, F1):** `force` alone is not enough, because Laravel reads `$_SERVER` first. phpunit.xml also carries matching `<server>` entries, and a nested-process test proves it.
- `tests/TestCase.php` fails fast unless the environment is `testing` and the database is SQLite `:memory:`.
- The `test` service mounts no data volume, so even a misconfiguration cannot reach app data.

### Configuration (names only, never values)
| Name | Reviewer (`docker-compose.yml`) | Dev overlay | Tests (phpunit, forced) | Notes |
|---|---|---|---|---|
| APP_ENV | production | local | testing | |
| APP_DEBUG | false | true | (default) | Debug pages leak request data |
| APP_URL | http://localhost:${APP_PORT} | same | – | |
| APP_KEY | not set | not set | not set | Never committed, never set in compose |
| APP_KEY_FILE | /var/www/html/storage/app.key | same | ephemeral | Created by the entrypoint; read by config/app.php |
| APP_PORT | 8000 (interpolation only) | same | – | Host port, bound to 127.0.0.1 |
| LOG_CHANNEL / LOG_LEVEL | stderr / info | stderr / debug | null | Security events go to the `security` channel (JSON, stderr) |
| DB_CONNECTION / DB_DATABASE | sqlite / storage/database/database.sqlite | same | sqlite / :memory: | DB_URL stays unset |
| SESSION_DRIVER | **file** | file | array | ADR-15: no IP or user agent per session; logout deletes the file. Defaults HttpOnly and SameSite=lax; SESSION_SECURE_COOKIE unset on http://localhost (RR1) |
| CACHE_STORE | database | database | array | Rate limiters and the TOTP replay guard need a shared store; never `array` outside tests |
| QUEUE_CONNECTION | sync | sync | sync | No worker |
| MAIL_MAILER | log | log | array | Password reset is disabled (10.8), so no secrets reach the log |
| FILESYSTEM_DISK | local | local | – | Disks: `local` (`serve => false`) and `profile_pictures` (storage/app/private/profile-pictures, no `url`, no `serve`) |
| HASH_DRIVER; ARGON_MEMORY, ARGON_TIME, ARGON_THREADS | argon2id; framework defaults | same | argon2id; 1024, 1, 1 (forced) | ADR-34. The build asserts `PASSWORD_ARGON2ID` is defined |
| Trusted proxies | none | none | – | No `trustProxies`; never `*` |
| Build args UID/GID | 1000/1000 | host user on Linux | – | |

### Security headers and upload limits
| Control | Lives in | Why |
|---|---|---|
| NFR-2 headers and CSP on every app response | Laravel SecurityHeaders middleware | Feature tests can assert them |
| `nosniff`, CSP `sandbox` and similar on the picture response | Picture controller | Same reason |
| Static-file headers, `server_tokens off`, `fastcgi_hide_header X-Powered-By` | nginx | Only for responses nginx produces itself |
| 2 MB, 4000×4000 and decodable-image rules | Laravel validation and ImageSanitizer | The authoritative check; tested |
| `upload_max_filesize=10M`, `post_max_size=12M`, `client_max_body_size 12m` | php.ini and nginx | Ceiling against denial of service, with headroom (ADR-25). 2–10 MB gets the app's size error. 10–12 MB gets a "failed to upload" field error. Above 12 MB, nginx returns 413 (7.4 amendment, RR6). |
| `memory_limit=256M` | php.ini | GD needs about 64 MB for a 4000×4000 truecolor image. ImageSanitizer checks the header dimensions before decoding. |

### Logging and observability
- PHP and Laravel logs go to stderr. FPM worker output reaches the container log through the image's `docker.conf` [fetched]. The FPM access log is off; nginx logs requests to stdout.
- FPM's `log_limit=8192` truncates long lines, so log context stays small.
- Security events (NFR-5) go to the `security` channel at WARNING, with `event`, `user_id`, `ip`, `route`, `method`, `reason` and `miner_id` where relevant. Readers run `docker compose logs app`.
- Health: `docker compose ps`. The app is healthy once FPM is listening; the web container is healthy once `/up` passes through nginx, FPM and Laravel.
- Rollback: `git checkout <previous>`, then `docker compose up --build --wait`. `down -v` resets all data.

### Ignore and attribute files
- **`.dockerignore`:**
  - Exclude: `.git`, `.env`, `.env.*` (keep `!.env.example`), `node_modules`, `vendor`, `public/build`, `public/hot`, `public/storage`, `storage/app/**`, `storage/framework/**`, `storage/logs/**`, `storage/*.key`, `storage/database/**`, `bootstrap/cache/*.php`, `database/*.sqlite*`, `.phpunit.cache`, `.kiro`, `.idea`, `.vscode`, `docker-compose*.yml`.
  - **Keep** `tests/`, `docker/`, `README.md`, `.gitignore`, `.gitattributes` and `.env.example`. The in-suite repository checks read them (ADR-33).
- **`.gitignore`:** the Laravel default, plus `/storage/database/`, `*.sqlite*`, `.env.*` with `!.env.example`, and `docker-compose.override.yml`.
- **`.gitattributes`:** `* text=auto eol=lf`; `*.sh text eol=lf`; `docker/** text eol=lf`; `*.jpg *.jpeg *.png *.webp *.gif binary`. It must be in the first commit: CRLF line endings would break `entrypoint.sh`.

### Optional CI (owner: cicd; decided at the tasks phase)
- GitHub Actions on push and pull request: `permissions: contents: read`, actions pinned by SHA, no secrets.
- Steps: `docker compose build`, then Pint, then `docker compose run --rm test`.
- Smoke job: `docker compose up --wait`, then curl checks. NFR-2 headers on `/login`; `/index.php`, `/x.php`, `/storage/x` and `/.env` return 404; `/up` returns 200.

### Risks
1. **Tests wiping the dev database.** Mitigated by the separate `test` service, `force="true"`, the TestCase guard and no `config:cache`.
2. **APP_KEY lost while the database survives,** which makes 2FA secrets unreadable. Mitigated: the key and the database share one volume and the key is never overwritten (ADR-21, ADR-22).
3. **A scaffolded `.env` with a real key gets committed or copied into an image.** Covered by `.gitignore`, `.dockerignore` and a secret scan before the first commit.
4. **CRLF in `entrypoint.sh`.** Covered by `.gitattributes` and `COPY --chmod`.
5. **Windows bind-mount slowness in dev.** State stays on the volume. NFR-7 is measured on the reviewer stack, which has no bind mount.
6. **A `package-lock.json` made on Windows may lack Linux optional packages** (rollup, lightningcss, the Tailwind oxide binary), so `npm ci` fails in the Linux stage [memory]. If so, regenerate the lockfile in a Node container.
7. **Clock drift in the Docker Desktop VM breaks TOTP.** README troubleshooting: compare `docker run --rm alpine date -u` with the host clock.
8. **Stale image after `git pull`.** The documented commands include `--build`.
9. **Laravel's `local` disk ships with `'serve' => true` [fetched].** Set it to false; nginx also blocks `/storage/`.
10. **Compose version:** `up --wait` and `run --build` need a recent Compose v2. Verify the minimum during implementation and put it in the README.

### Approvals needed before implementation
- Pulling `node:24-trixie-slim` (or the verified equivalent tag) and `nginx/nginx-unprivileged:1.30-alpine`. The 2026-12-07 approval covers only the PHP and Composer images.
- That `composer install` and `npm ci` inside the image build stages fall under the existing approval for installing the project's packages.
- Local Docker commands during implementation:
  - `docker buildx imagetools inspect` (reads registry manifests, to pin digests)
  - `docker compose build`
  - `docker compose up --build --wait`
  - `docker compose run --rm --build test`
  - `docker compose config`
  - `docker compose down -v` (deletes the local volume only)

## Decisions
| ID | Decision | Options considered and trade-offs | Why |
|---|---|---|---|
| ADR-1 | Laravel 13.x, PHP 8.4 | **Laravel 12:** security fixes end 2027-02-24. **13:** current, PHP 8.3–8.5. | Current major with the longest support; 8.4 matches tech.md. |
| ADR-2 | `laravel/laravel` + `laravel/fortify` + hand-written Blade | **Livewire kit:** 2FA UI done and tested. But reviewers must read a large generated surface (Flux, Livewire pages, modals). It ships out-of-scope delete-account, passkeys, email verification and appearance pages; chisel cannot remove delete-account and is interactive (unproven in Docker). It adds the `/livewire/update` endpoint with client-mutable component state, and Alpine/Livewire complicates a strict CSP (inferred). **Inertia React/Vue/Svelte kit:** the same removals plus a TypeScript SPA and Wayfinder build breakage when features are removed (docs). **Minimal:** only the routes the requirements need, 2FA logic all Fortify's, full control of accessible markup, strict CSP. Costs about 10 views and a settings controller. | Smallest attack and review surface with complete 2FA. |
| ADR-3 | PHPUnit 12 | **Pest:** installer default, needs conversion. **PHPUnit:** skeleton and kit default. | No installer in Docker; no conversion step. |
| ADR-4 | Assets built in a Node 24 Docker stage; `withoutVite()` in tests | **Host npm:** breaks NFR-8 for reviewers. **Committed `public/build`:** generated files drift from source. **Plain CSS with no build:** no npm supply chain, but drops Tailwind, which tech.md names. **Build stage:** Docker-only and reproducible, but a dev bind mount hides the built files. | Docker-only and keeps the tech.md stack. |
| ADR-5 | nginx + php-fpm | **`artisan serve`:** one process, but `server.php` hands any existing `public/` file to the built-in server, which would run a stray `.php`; dev-only; few workers. **FrankenPHP:** single binary, but `php_server` runs any `.php` under root unless custom matchers are written. **nginx + fpm:** Laravel's documented config runs only `index.php` and returns 404 for other `.php`; honest `REMOTE_ADDR`; costs two processes. | Defence in depth for 7.7 and 6.5. |
| ADR-6 | Native GD in ImageSanitizer | **Laravel Image facade:** adds intervention/image and intervention/gif; broad allow-list (BMP, GIF, AVIF, HEIC, JXL); `dimensions()` decodes the full image, so no gate before decoding; default output keeps the input format. **Imagick:** many formats, ImageMagick's CVE history, needs a policy.xml, keeps EXIF unless stripped. **GD:** about 30 visible lines, no dependency. | Every layer is visible in code and the gate runs before decoding. |
| ADR-7 | Output is always lossy WebP q80, fitted within 512 px (512 pending Q1) | **Keep input format:** three encoders and content types; a lossless PNG-to-PNG re-encode can carry crafted pixel-data payloads. **Fixed PNG or JPEG:** PNG is large and lossless; JPEG loses alpha. **WebP:** one type, alpha, small, resampled. | Destroys payloads, one fixed content type. |
| ADR-8 | Bomb and EXIF handling: 2 MB cap, `getimagesize` header gate (≤ 4000 per side) before decode, `memory_limit` 256M; EXIF removed by re-encoding | **Decode then check:** memory may run out first. **Laravel `dimensions` rule alone:** same header read but only advisory. | Bounds memory before allocation; GD writes no metadata. |
| ADR-9 | Audit immutability: model guards **and** SQLite triggers | **Model events only:** miss `query()->update()` and `DB::table()`. **Triggers only:** generic error, driver-specific SQL. | Makes 6.4 literally true; clear domain error. |
| ADR-10 | Audit rows keep foreign keys (restrict) plus value copies of the old URL, new URL and IP | **Denormalise user and miner details too:** more personal data. **Foreign keys only:** values would be lost. | Minimal data; users and miners are never deleted. |
| ADR-11 | Pool limiter keyed per user ID, as route middleware | **Per IP:** Docker NAT and shared networks merge users. **Per user and miner:** spreads across miners, which is not what 4.8 says. Placement: the priority list guarantees auth, throttle, bindings, can, so 404, 422 and unchanged requests all count. | Matches 4.8; the 429 is logged in the callback. |
| ADR-12 | Ownership: Policy with `denyAsNotFound` via `can:`, scoped lists, uniform 404 renderer | **Scoped binding (`user()->miners()->findOrFail`):** same 404 by construction, but cannot tell "not yours" from "missing", so NFR-5 needs an extra query, and there is no Policy. **Both:** the Policy becomes unreachable code. | Idiomatic, one place to log. Parity comes from code, not `APP_DEBUG`. |
| ADR-13 | Private disk plus authenticated controller | **Public disk and `storage:link`:** violates 7.7 and 7.9. **Signed temporary URLs on `local` (serve):** links can be shared and add a route. | Only the owner can read; fixed type and nosniff. |
| ADR-14 | CSRF token always required (RequireCsrfToken) | **Laravel 13 default (same-origin header or token):** same security, but NFR-1 says "require a valid CSRF token". **Origin-only:** no token, and not sent over plain HTTP. | Literal NFR-1, at least as strong. |
| ADR-15 | File sessions, database cache | **Database sessions:** store IP and user agent (NFR-4). **Cookie sessions:** a copied cookie still works after logout (1.9). **File:** invalidation deletes the file. | NFR-4 and 1.9; the database cache gives an atomic-enough limiter. |
| ADR-16 | Canonical pool URL (A3) and no trimming for `pool_url` and `worker_name` | Trim everything (framework default) breaks the literal 5.5 and 3.6. | One comparison form for 4.7; literal 5.5. |
| ADR-17 | Fortify features off: resetPasswords, emailVerification, updateProfileInformation, updatePasswords, passkeys | Keeping the stub defaults means unused routes and code. | Smallest surface (password reset pending Q2). |
| ADR-18 | Two containers: official `php:8.4-fpm-trixie` (pinned by index digest) for the app, and `nginx/nginx-unprivileged` for the web server | `php:8.4-cli` with artisan serve; Alpine variants; `serversideup/php`; FrankenPHP; nginx and FPM in one container under a supervisor | First-party image with container-ready logging. glibc avoids musl surprises with GD and npm native binaries. Two single-process containers need no supervisor. Extends ADR-5. |
| ADR-19 | `app` image without dev dependencies; a `test` image (`FROM app`) adds them. Tests run in a `test` service with `network_mode: none` and no data volume. | One image with dev deps; tests in the `app` container | Compose env vars beat non-forced phpunit env [fetched], so tests in `app` could migrate the real database. The `test` service cannot reach it and proves "no network calls". This replaces the architect's `docker compose run --rm app php artisan test`. Task 3 found that isolation also needs phpunit.xml `<server>` entries next to `force` (TS8, F1). |
| ADR-20 | `docker-compose.yml` is the complete reviewer/CI path; `docker-compose.dev.yml` is an explicit dev overlay | Profiles; a committed `docker-compose.override.yml` | An override file loads automatically and would bind-mount a clean checkout without `vendor/`, breaking the reviewer run. |
| ADR-21 | All state in one named volume at `storage/`: SQLite file, pictures, sessions, app key | Volume at `database/`; SQLite on a bind mount | The database, uploads and APP_KEY live and die together, so encrypted 2FA secrets always match their key. A Linux filesystem gives reliable SQLite locking. |
| ADR-22 | APP_KEY in `storage/app.key`, created once by the entrypoint; `config/app.php` reads `APP_KEY_FILE` first | Host `.env` plus `key:generate` (the architect's draft); entrypoint exports `APP_KEY` only | No key in the repo or any image layer (NFR-3). It survives container re-creation and works for `run` and `exec`. `key:generate` would overwrite an existing key. |
| ADR-23 | Idempotent entrypoint: directories, key, then (FPM start only) create the SQLite file, `migrate --force`, `view:clear` | A documented manual sequence; a one-shot init service | One command to start (9.1). Migrations never run for `run … test`. |
| ADR-24 | Security headers in Laravel middleware; nginx adds headers only to responses it generates itself | nginx only; both everywhere | Feature tests run without nginx, and doubling the headers on app responses gives conflicting values. |
| ADR-25 | Upload ceilings: `upload_max_filesize=10M`, `post_max_size=12M`, nginx `client_max_body_size 12m`; the app's `max:2048` is authoritative | Architect 8M/10M; test plan ≥3M/4M; "slightly above 2 MB" | A typical 4–8 MB phone photo gets a proper field error, not a bare 413. Above 12 MB a 413 is the documented ceiling (7.4 amendment, RR6). |
| ADR-26 | Logs to stderr; `security` channel as JSON lines | Log files on the volume | No rotation needed inside the container. The reviewer sees events with `docker compose logs app`. Compose log rotation caps the size. |
| ADR-27 | Reviewer stack runs `APP_ENV=production`, `APP_DEBUG=false`; the dev overlay runs `local`/`true` | `local` with debug off | Shows the security behaviour as deployed. Seeding needs `--force`. |
| ADR-28 | Port published on `127.0.0.1` only; `app` on an internal network with no egress; non-root, `cap_drop: [ALL]`, `no-new-privileges` | Publish on 0.0.0.0 | Not reachable from the LAN, and PHP has no outbound path. |
| ADR-29 | No starter kit, so the Fortify install is cleaned up: features limited to `registration()` and `twoFactorAuthentication(confirm, confirmPassword)`; unused action stubs and the published passkeys migration deleted; `laravel/sail` removed from require-dev | Keep the stub defaults | Smallest surface, and it implements 10.8. Extends ADR-17. |
| ADR-30 | TOTP replay guard: a custom `TwoFactorAuthenticationProvider` bound in AppServiceProvider. It uses `verifyKeyNewer()` to find the **matched** time step, stores it under `totp-step:` + HMAC-SHA256(secret, APP_KEY) in the **database** cache store (explicitly, not the default store) for 300 s, and refuses any step at or before the stored one. | Fortify's default provider (keys on `md5(code)` with a 60 s TTL, stores the current step [V]); a `users.two_factor_last_used_step` column (the provider interface gets only `secret` and `code`, so finding the user would mean reaching into the session) | Makes 2.8 true for current-step and next-step replays, keys per account (one secret per account), and tests exercise the same store as runtime. Verify `verifyKeyNewer` return semantics at scaffold. |
| ADR-31 | PHPUnit 12. Upload fixtures are real `UploadedFile` objects built at test time with GD and byte edits; assertions use a unique marker. No binary or webshell fixtures are committed. | `UploadedFile::fake()`; committed sample files | `fake()` derives the MIME type from the file name, so it would not exercise content sniffing. Committed webshells get flagged by antivirus and GitHub. |
| ADR-32 | One pool URL grammar, recorded in "PoolUrl rules" below: no trimming; ASCII hosts; at least two labels with an alphabetic or `xn--` TLD; bracketed IPv6 only; IPv4 without leading zeros; port 1–65535 without leading zeros or sign | The architect's `FILTER_VALIDATE_DOMAIN` only (accepts single-label hosts); trimming (Laravel default) | One definition for the parser, the tests and the README. The literal 5.5 holds, since leading and trailing spaces are rejected. |
| ADR-33 | In-suite repository checks read only files present in the test image: README.md, .gitignore, .gitattributes, .env.example, docker/. Checks on the compose files (APP_KEY absent, 127.0.0.1 binding, no privileged mode) run at the gate with `docker compose config`. | Read compose files in the suite | `.dockerignore` excludes the compose files, so in-suite checks on them would pass on the dev bind mount and fail on a clean checkout (8.5). |
| ADR-34 | Passwords hashed with Argon2id (`HASH_DRIVER=argon2id`), with low-cost Argon values only in tests | bcrypt (framework default; ignores bytes after 72); bcrypt plus a 72-byte maximum | NFR-1 amendment (re-approved 2026-12-07): long passwords are checked in full. The official PHP image is built with Argon2 support [memory]; the Dockerfile asserts `defined("PASSWORD_ARGON2ID")`. |
| ADR-35 | Common-password list bundled in the repository (`resources/security/common-passwords.txt`) and checked locally. **Updated 2026-12-08:** the 10,000 list had only 10 entries of 12+ characters, so the user approved the SecLists top-1,000,000 list, filtered to entries of 12+ characters (task 6a). | `Password::uncompromised()` (calls the HIBP API, a network call); a hand-written short list | 10.9 forbids network calls. A known public list is reviewable. The download was approved with group D on 2026-12-07. |
| ADR-36 | Uploads are rejected for a PHP-executable client name (7.11) and for PHP code in the raw bytes (7.12), before decoding. Re-encoding stays as the last layer for payloads a byte scan cannot see. | Content-only acceptance with neutralisation (the original 7.2 and 8.3); name-based rejection only | The user decided on 2026-12-08 to reject rather than neutralise whenever the attack is visible. The scan looks only for `<?php` (any case) and `__HALT_COMPILER`: a 3-byte marker such as `<?=` would appear by chance in about 1 in 8 compressed 2 MB photos. TS2 changes: B1–B4 and B3b (raw `<?php`) and A8/B5 (`.php` names) are now **rejected**. A new B6 (marker compressed in a PNG `zTXt` chunk) and B2 without PHP (EXIF GPS only) prove neutralisation and EXIF stripping. |
| ADR-37 | Fortify JSON account routes the UI never uses (`two-factor.qr-code`, `two-factor.secret-key`, `two-factor.recovery-codes`, `password.confirmation`) are removed or answer 404. Password confirmation gets its own limiter and failure log. | Keep them behind `password.confirm` | Gate 3 S-M2 showed the secret was readable after 2FA was on (TH18 gap); gate 2 L5 and 10.8. The user approved 2.13 and 10.11 on 2026-12-08. |
| ADR-38 | CI security gate: reviewed detect-secrets false positives are allow-listed by hash; `.npmrc` gets `min-release-age=7`; the composer stage `FROM` carries a literal digest; `npm audit` covers dev packages (`--audit-level=high`); zizmor runs at `--min-severity low`. Base images are refreshed and the runtime image drops the build toolchain and Composer. | Skips without review; auditing prod deps only | Gate 3 S-M3, S-M4 and the open questions; the user approved all of it on 2026-12-08. |

## Requirement coverage
| ID | Satisfied by |
|---|---|
| 1.1 | `register.store` → CreateNewUser → Fortify signs in → 302 /miners |
| 1.2 | CreateNewUser: lowercase, `unique:users,email`; unique index on `users.email` |
| 1.3 | `Password::defaults(min 12)` through PasswordValidationRules |
| 1.4 | `confirmed` rule |
| 1.5 | `login.store` pipeline (CanonicalizeUsername → AttemptToAuthenticate → PrepareAuthenticatedSession) |
| 1.6 | `auth.failed` for both cases (RedirectIfTwoFactorAuthenticatable.php:124-127) |
| 1.7 | `throttle:login` (5/min, lower(email)\|IP) runs before the controller → 429 |
| 1.8 | PrepareAuthenticatedSession.php:37; 2FA path TwoFactorAuthenticatedSessionController.php:72 |
| 1.9 | AuthenticatedSessionController.php:102-106; file session deleted |
| 1.10 | `auth` on every miner, profile and settings route → 302 /login |
| 2.1 | `settings.two-factor` pending state: QR `<img>` plus secret as text |
| 2.2 | `two-factor.confirm` sets `two_factor_confirmed_at` |
| 2.3 | Invalid code gives an error; with `confirm => true` an unconfirmed secret is not enforced |
| 2.4 | Recovery codes shown after confirmation and in `<details>` |
| 2.5 | RedirectIfTwoFactorAuthenticatable → `login.id` → 302 /two-factor-challenge |
| 2.6 | A pending sign-in is not authenticated; all app routes use `auth`; challenge routes use `guest` |
| 2.7 | TwoFactorAuthenticatedSessionController.php:60-62 → failed response |
| 2.8 | Custom TwoFactorAuthenticationProvider (ADR-30): matched time step per secret in the database cache store; same or earlier steps refused. Fortify's default provider is not relied on (TH15). |
| 2.9 | `replaceRecoveryCode()` (TwoFactorAuthenticatable.php:61-67) |
| 2.10 | `throttle:two-factor` (5/min per `login.id`) |
| 2.11 | `password.confirm` on Fortify 2FA routes (routes.php:146-176) and on the settings page; timeout 900 s. Whether sign-in itself sets the confirmation timestamp: verify at scaffold. |
| 2.12 | Fortify encrypter (EnableTwoFactorAuthentication.php:44-46) |
| 3.1 | `miners.store` → user's miners relation `create` → 302 /miners |
| 3.2 | `user_id` not fillable and not in the rules |
| 3.3 | name required\|max:100; trimmed, blank becomes null |
| 3.4 | `ip` rule |
| 3.5 | StratumPoolUrl |
| 3.6 | worker_name regex `\A…\z`, max:64, not trimmed |
| 3.7 | index scoped to the user's miners |
| 3.8 | Empty state with a link to `miners.create` |
| 3.9 | `paginate(25)` |
| 4.1 | `miners.pool-url.update` → ChangeMinerPoolUrl → "Pool URL changed." |
| 4.2 | MinerPolicy denyAsNotFound plus the uniform 404 renderer (HTML and JSON) |
| 4.3 | `can:update,miner` stops the request before validation and the Action |
| 4.4 | `auth` → 302 /login; guest CSRF failure on an `auth` route → 302 /login |
| 4.5 | The Form Request validates only `pool_url`; the Action receives a PoolUrl |
| 4.6 | StratumPoolUrl → 302 back; Action not called |
| 4.7 | Canonical comparison → Unchanged → flash, no write |
| 4.8 | `throttle:pool-change` ordered before bindings and policy (Kernel.php:103-114); 429 |
| 5.1 | PoolUrl scheme case-insensitive, stored lower case (Miner mutator and Action) |
| 5.2 | PoolUrl host checks |
| 5.3 | PoolUrl port 1–65535 |
| 5.4 | Anchored pattern (no userinfo, path, query or fragment) |
| 5.5 | Raw-string length and whitespace checks; `pool_url` not trimmed |
| 5.6 | The same rule in StoreMinerRequest and UpdateMinerPoolUrlRequest |
| 6.1 | `pool_change_logs` row (user, miner, created_at UTC, old, new, IP) |
| 6.2 | `DB::transaction` around the conditional UPDATE and the INSERT |
| 6.3 | The audit INSERT exists only in the Action, after every gate and the unchanged check |
| 6.4 | No routes; model guards; SQLite triggers |
| 6.5 | TrustProxies default (TrustProxies.php:54); `$request->ip()`; FastCGI `REMOTE_ADDR` |
| 6.6 | `miners.show` history, newest first, paginated |
| 7.1 | `profile-pictures.store`; shown on `profile.show` and in the nav via `profile-pictures.show` |
| 7.2 | `mimes` (content), getimagesize type and a full GD decode; client name, extension and MIME are never used |
| 7.3 | Form Request or ImageRejected gives a field error; a file is written only after a successful encode |
| 7.4 | `max:2048`, `dimensions` and the header gate; php.ini 10M/12M and nginx 12m ceilings (ADR-25); above 12 MB nginx 413 (7.4 amendment) |
| 7.5 | ImageSanitizer re-encodes; original bytes never stored |
| 7.6 | `Str::random(40).'.webp'` |
| 7.7 | `profile_pictures` disk under `storage/app/private`, serve off; nginx root `public/` |
| 7.8 | `profile-pictures.show`: fixed `image/webp` plus nosniff |
| 7.9 | UserPolicy `viewProfilePicture` denyAsNotFound |
| 7.10 | Action deletes the previous file after the DB update |
| 7.11 | Explicit `NotPhpFileName` check in UpdateProfilePictureRequest. Laravel's own `mimes` and `image` rules also refuse PHP extensions (TS8 F2). |
| 7.12 | `ImageSanitizer::assertNoPhpCode()` scans the raw bytes before any decode; SecurityLog reasons `php_extension` and `php_code` (ADR-36). As built (task 10): the rules run as `bail\|required\|file\|NotPhpFileName\|max:2048\|mimes:jpg,jpeg,png,webp\|dimensions`, so each rejection gets one message and one log reason. The 7.12 message is "Files that contain PHP code are not accepted." |
| 8.1 | Test through `miners.pool-url.update`: assert 404, `pool_url` unchanged, `PoolChangeLog::count() === 0` |
| 8.2 | Real `UploadedFile` fixture A1 (TS2.1; not `UploadedFile::fake()`, whose MIME comes from the name, ADR-31) posted to `profile-pictures.store` with `Storage::fake('profile_pictures')`: `picture` error, disk empty, path null |
| 8.3 | (a) A GD-made JPEG named `photo.jpg` with `<?php` in a COM segment is rejected and nothing is stored (7.12). (b) A PNG with the marker compressed in a `zTXt` chunk (no raw `<?php`) is accepted; the stored name matches `/\A[A-Za-z0-9]{40}\.webp\z/`, the bytes are `RIFF…WEBP`, and neither the marker nor `Exif` is present. |
| 8.4 | Test plan maps each test to an ID in this table |
| 8.5 | `docker compose run --rm --build test` (ADR-19); forced in-memory SQLite, array cache, `withoutVite()`, `network_mode: none` |
| 9.1 | README "Run it": the Docker-only steps from the container contract |
| 9.2 | README "Two-factor", linking config/fortify.php, FortifyServiceProvider, AppServiceProvider limiters, TwoFactorSettingsController and the views |
| 9.3 | README "Upload protection", linking the Form Request, ImageSanitizer, StoreProfilePicture, filesystems disk, ProfilePictureController and the nginx config |
| 9.4 | README sections linking MinerPolicy, routes/web.php, PoolUrl, StratumPoolUrl, AppServiceProvider, ChangeMinerPoolUrl, PoolChangeLog and its migration |
| NFR-1 | RequireCsrfToken; Argon2id (ADR-34); session defaults; `{{ }}` only |
| NFR-2 | SecurityHeaders (global, prepended); nginx `always` for static files and nginx errors |
| NFR-3 | `.env.example` placeholders, key generated on first start, ignore files |
| NFR-4 | Data inventory; file sessions; dontFlash; `exception_ignore_args`; IDs-only SecurityLog; EXIF removed |
| NFR-5 | SecurityLog in MinerPolicy, the pool-change limiter callback, upload Form Request and Action (above 12 MB the nginx 413 has no user-ID log line: RR6) |
| NFR-6 | Accessible components, error summary, `autocomplete` (`current-password`, `new-password`, `one-time-code`), paste allowed, visible focus, targets ≥ 24 px, QR alt text plus secret text |
| NFR-7 | Indexes, pagination, no N+1, OPcache, code baked into the image, PerformanceSeeder (risk: Docker Desktop bind mounts) |
| NFR-8 | Multi-stage Docker build, compose, tests in the container |
| NFR-9 | Pint default preset, `vendor/bin/pint --test` |
| 10.1 | Compose environment and `.env.example` (Deployment, Configuration); ADR-21, ADR-22, ADR-27 |
| 10.2 | Error views with fixed text; `APP_DEBUG=false`; `zend.exception_ignore_args=On` |
| 10.3 | TOTP replay guard (ADR-30) |
| 10.4 | `two-factor` limiter, hourly limit |
| 10.5 | `login` limiter, per-IP limit |
| 10.6 | `profile-picture` limiter |
| 10.7 | `profile-pictures.show` response headers |
| 10.8 | Fortify features limited (ADR-17, ADR-29); route-inventory test |
| 10.9 | NotCommonPassword rule (ADR-35) |
| 10.10 | PlainText rule on user and miner names |
| NFR-10 | SecurityHeaders CSP and `no-store`; assets self-hosted by the Vite build |
| NFR-11 | LogAuthenticationEvents listener plus limiter callbacks |
| NFR-12 | Deployment section: compose hardening, digest-pinned images, lockfiles, no remote scripts (gate checks, ADR-33) |

## Accepted risks
Accepted by the user on 2026-12-08, for the local demo. The README lists each one as a known limit, with what production would do instead.
- **RR1:** Session cookie without `Secure` or the `__Host-` prefix on http://localhost. Production: HTTPS and `SESSION_SECURE_COOKIE=true`.
- **RR2:** Registration reveals whether an email is already registered (1.2; ASVS 6.3.8 is level 3).
- **RR3:** Audit IPs are the Docker gateway locally, and audit entries are kept forever. Production: a trusted proxy list and a retention period.
- **RR4:** Anyone with host access can edit the SQLite audit rows; there is no hash chain.
- **RR5:** With TOTP window ±1, a code is valid for about 90 s (ASVS 6.5.5 asks for 30 s at level 2). Replay is still refused (10.3).
- **RR6:** Uploads above 12 MB get an nginx 413 page with no field error and no log entry carrying a user ID.
- **RR7:** No personal-data export or erasure (out of scope).
- **RR8 (accepted 2026-12-08, gate 3):** OS packages in the Debian base image with no upstream fix: libxml2 CVE-2026-6653 (critical) and some util-linux, sqlite (FTS5, session) and curl highs. The app does not parse XML, does not use FTS5 or sessions, and makes no outbound calls, so none is reachable. Re-check at every image refresh.

## Open questions
1. ~~Proposed requirement changes~~: resolved 2026-12-07. The user re-approved all four groups (A–D); they are now part of requirements.md.
2. **Image pulls** for Node and nginx (Deployment, "Approvals needed"). This blocks the first implementation task, not design approval.
3. **Optional GitHub Actions CI** (cicd). Decided at the tasks phase.

Defaults taken in this design; the user can override any of them at design approval:
- Profile pictures are resized to fit within 512 × 512 px and always stored as WebP.
- No EXIF auto-rotation: no exif extension, and no EXIF parsing of untrusted input.
- Password reset, email verification, profile and password update, passkeys and "remember me" are not provided.
- APP_KEY lives in a key file on the data volume (ADR-22).
- Separate app and test images (ADR-19).
- An optional `DemoSeeder` prints random demo credentials. Nothing is seeded by default.
- Development keeps the checkout on `D:\` with the bind-mount overlay.
- Accessibility check: the automated markup tests, plus a Lighthouse audit and a keyboard checklist at the UI review gate. No Playwright or axe install.
- Pint runs as a wrapper test inside the suite and as its own command.

## Appendix A: Verified facts (architect consult, fetched 2026-12-07)
Fetched 2026-12-07. The Fortify lines are from tag v1.44.0; framework lines are from branch 13.x.

1. **Laravel 13 is current stable.** Released 2026-03-17, PHP 8.3–8.5, security fixes until 2028-03-17. Laravel 12 gets security fixes only until 2027-02-24. The skeleton requires `laravel/framework ^13.17` and `php ^8.3`. Sources: https://laravel.com/docs/13.x/releases, https://github.com/laravel/laravel/blob/13.x/composer.json
2. **Official starter kits.**
   - React, Svelte and Vue (Inertia 3 + TypeScript + shadcn), Livewire (Livewire 4 + Flux UI), and Agent Kit (no web UI or auth); WorkOS variants exist.
   - All use Fortify, with 2FA on by default (`confirm` and `confirmPassword`). Source: https://laravel.com/docs/13.x/starter-kits
   - The Livewire kit requires `laravel/fortify ^1.37.2`, `livewire/flux ^2.13.1`, `livewire/livewire ^4.1`, larastan and `laravel/chisel`, and ships PHPUnit 12.
   - It includes a delete-account form, passkeys, email verification and appearance settings. `chisel.php` can remove email verification, registration, 2FA, passkeys and password confirmation, but not account deletion. Source: github.com/laravel/livewire-starter-kit (composer.json, chisel.php, resources/views/pages/settings/)
3. **Breeze** is at v2.4.2 (2026-05-14) and installs on Laravel 13, but its README says "Laravel 11.x and prior" and the installer no longer offers it. It has no Fortify or 2FA. Source: https://packagist.org/packages/laravel/breeze
4. **Test runner.** `laravel new` defaults to Pest unless `--phpunit` is given (installer `src/NewCommand.php`). `composer create-project laravel/laravel` (13.x) and the kit repos ship `phpunit/phpunit ^12.5` with no Pest. Our Docker path has no installer, so the default is PHPUnit.
5. **Fortify 1.44.0** (2026-11-23) requires `bacon/bacon-qr-code ^3`, `pragmarx/google2fa ^9` and `laravel/passkeys ^0.3`. Source: https://packagist.org/packages/laravel/fortify
   - Fortify is headless: the app must supply the views.
   - Blade gets the QR code from `twoFactorQrCodeSvg()` and the codes from `recoveryCodes()`.
   - The challenge accepts `code` or `recovery_code`. Source: https://laravel.com/docs/13.x/fortify#two-factor-authentication
6. **Encryption at rest (2.12).** `src/Actions/EnableTwoFactorAuthentication.php:44-46` stores the secret and the JSON of 8 recovery codes through `Fortify::currentEncrypter()->encrypt(...)`. `src/TwoFactorAuthenticatable.php:61-67`: `replaceRecoveryCode()` swaps the used code for a new one and re-encrypts.
7. **Replay protection (2.8).**
   - `src/TwoFactorAuthenticationProvider.php:75-84` uses cache key `'fortify.2fa_codes.'.md5($code)` and `verifyKeyNewer(...)` against the cached time step, then stores it for `(window ?: 1) * 60` s.
   - The cache is injected at `src/FortifyServiceProvider.php:72-74`.
   - Caveats: the key is per code value, not per user, and the protection needs a shared cache store.
8. **Challenge controller.** `src/Http/Controllers/TwoFactorAuthenticatedSessionController.php:60-62`: a recovery code is replaced, otherwise `hasValidCode()` runs. Lines 70-72: on success it logs in and regenerates the session.
9. **Login pipeline.**
   - `src/Actions/RedirectIfTwoFactorAuthenticatable.php:124-127` returns the same `auth.failed` error for an unknown user and a wrong password. Lines 156-157 store `login.id` and `login.remember` without logging in.
   - `src/Actions/PrepareAuthenticatedSession.php:37` regenerates the session.
   - `src/Http/Controllers/AuthenticatedSessionController.php:102-106`: logout invalidates the session and regenerates the token. Line 86: the `EnsureLoginIsNotThrottled` pipe is skipped when `limiters.login` is set.
10. **Throttling (1.7, 2.10).**
    - `routes/routes.php:37-46` adds `throttle:{fortify.limiters.login}` to `login.store`; lines 38 and 143 do the same for `two-factor.login.store`.
    - `stubs/FortifyServiceProvider.php:38-45` defines `login` as 5/min keyed `lower(email)|ip` and `two-factor` as 5/min keyed by session `login.id`. `stubs/fortify.php:117-119` wires both.
    - So both limits exist by default; nothing needs adding. A throttled request gets an HTTP 429 from ThrottleRequests.
11. **2FA management routes.** `routes/routes.php:146-176` adds `password.confirm` to every one when `confirmPassword` is on. Names: `two-factor.enable`, `.confirm`, `.disable`, `.qr-code`, `.secret-key`, `.recovery-codes`, `.regenerate-recovery-codes`. Password confirmation routes are `password.confirm` and `password.confirm.store` (lines 119-130), and they are not throttled.
12. **Defaults in the `fortify.php` stub** (lines 63, 76, 165-176): `lowercase_usernames => true`, `home => '/home'`. The features array enables registration, resetPasswords, updateProfileInformation, updatePasswords, twoFactorAuthentication (confirm, confirmPassword) and passkeys.
13. **Passkeys.** `fortify:install` publishes all provider tags (`src/Console/InstallCommand.php:34-36`), and the `fortify-migrations` tag includes the passkeys migration (`src/FortifyServiceProvider.php:206-209`). Fortify calls `LaravelPasskeys::ignoreRoutes()` (line 123), so the package registers no routes. Its own passkey routes exist only when `Features::passkeys()` is on (`routes.php:179-180`).
14. **TrustProxies (6.5).** `src/Illuminate/Http/Middleware/TrustProxies.php:54` resets trusted proxies to `[]` on every request. Line 69 falls back to `config('trustedproxy.proxies')`. Lines 71-74 trust `'*'` only on Laravel Cloud (`LARAVEL_CLOUD=1`, `Support/helpers.php:234-237`), on Forge (`FORGE_SERVER_ID` and an `*.on-forge.com` host) or on Vapor. By default `X-Forwarded-For` is therefore ignored and `$request->ip()` returns `REMOTE_ADDR`. Docs: https://laravel.com/docs/13.x/requests#configuring-trusted-proxies
15. **CSRF.** `Foundation/Http/Middleware/PreventRequestForgery.php:91-108` lets a request through if it is a read verb, running unit tests, in the except list, has `Sec-Fetch-Site: same-origin` (`hasValidOrigin()`, protected, lines 139-155) or has a matching token. Otherwise it throws TokenMismatchException. Docs say "the CSRF middleware is automatically disabled for all routes when running tests". Source: https://laravel.com/docs/13.x/csrf
16. **Middleware priority.** `Foundation/Http/Kernel.php:103-114` orders AuthenticatesRequests, then ThrottleRequests, then SubstituteBindings, then Authorize. The CSRF middleware is in the web group (`Foundation/Configuration/Middleware.php:509`) but not in the priority list, so it runs before `auth`.
17. **Middleware configuration API.** `Foundation/Configuration/Middleware.php` has `prepend()` (168), `replace()` (213), `replaceInGroup()` (320), `web(append, prepend, remove, replace)` (358) and `trimStrings(except)` (670).
18. **Exception rendering.** `Foundation/Exceptions/Handler.php:683-711`: `prepareException()` runs before `renderViaCallbacks()`. Lines 745-755: ModelNotFound becomes NotFoundHttpException(message), AuthorizationException with a status becomes HttpException(status, "Not Found"), and TokenMismatch becomes HttpException(419). Lines 1094-1106: with debug off, JSON contains the HttpException message, so 404 bodies differ between the two causes.
19. **Validation.** `image` allows jpg, jpeg, png, bmp, gif, webp, avif, heic and heif (SVG off). `mimes` and `File::types` read the file content. `dimensions` takes max_width and max_height. File sizes are in KB. Source: https://laravel.com/docs/13.x/validation#rule-image
20. **Laravel 13 image API.** It needs `composer require intervention/image:^4.0` and runs on GD or Imagick. It "processes images in original format by default". Its `InterventionDriver` allow-list includes BMP, GIF, AVIF, HEIC and JXL, and `dimensions()` fully decodes the image. Intervention is at 4.4.3 (2026-12-03). Sources: https://laravel.com/docs/13.x/images, `src/Illuminate/Image/Drivers/InterventionDriver.php`
21. **GD drops EXIF on encode.** "GD unfortunately discards any Exif data in the encoding process" (https://image.intervention.io/v4/basics/configuration-drivers). Secondary source; a test asserts it.
22. **getimagesize** returns width, height and an IMAGETYPE constant. The manual's caution: "Do not use getimagesize() to check that a given file is a valid image" (https://www.php.net/manual/en/function.getimagesize.php). The design uses it only as a gate before decoding.
23. **Skeleton defaults.**
    - `config/filesystems.php`: the `local` disk root is `storage/app/private` with `'serve' => true`.
    - `.env.example`: `APP_DEBUG=true`, `SESSION_DRIVER=database`, `CACHE_STORE=database`, `MAIL_MAILER=log`, `DB_CONNECTION=sqlite`.
    - `phpunit.xml`: in-memory SQLite, array cache and session, `BCRYPT_ROUNDS=4`.
    - `config/session.php`: `http_only=true`, `same_site=lax`.
    - The users migration's `sessions` table stores `ip_address` and `user_agent` (lines 30-36).
24. **nginx.** The Laravel 13 config (https://laravel.com/docs/13.x/deployment#nginx) runs PHP only for `location ~ ^/index\.php(/|$)` and has `location ~ \.php$ { return 404; }`. Its sample sends `X-Frame-Options "SAMEORIGIN"`; NFR-2 needs DENY.
25. **`php artisan serve`.** `Foundation/resources/server.php:12-13` returns `false` for any file that exists under public/. The PHP built-in server then handles it, which runs a `.php` file (inferred from built-in server behaviour).
26. **FrankenPHP.** `php_server` runs any `.php` under its root by default (https://frankenphp.dev/docs/config/).

## Appendix B: Assumptions (architect consult)
- **A1** Laravel 13.x latest minor, PHP 8.4 (FPM and CLI), SQLite, PHPUnit 12.
- **A2** Email is trimmed and lowercased at registration (Fortify `lowercase_usernames` does it at login), so uniqueness is case-insensitive.
- **A3** The canonical pool URL is `lower(scheme)://lower(host):port`. The port has no leading zeros and a lone trailing `/` is dropped. Both "same as current" (4.7) and storage use this form. Hosts are ASCII only: punycode is accepted, Unicode IDN is rejected.
- **A4** "Letters" in 3.6 means ASCII A–Z and a–z.
- **A5** `pool_url` and `worker_name` are not trimmed, so 5.5 and 3.6 hold literally. `name` and `ip_address` are trimmed, so a blank name counts as empty.
- **A6** The miner list shows newest first. Pool change history is paginated 25 per page, newest first.
- **A7** No EXIF auto-rotation (no exif extension), so some phone photos may show sideways.
- **A8** `auth.password_timeout` is 900 s, so a password confirmation counts for 15 minutes (2.11). A timeout of 0 breaks Fortify's redirect-to-intended flow.
- **A9** Not provided: password reset, email verification, profile or password update, passkeys and a "remember me" checkbox.
- **A10** Reviewers open http://localhost:8000 served directly by nginx, with no HTTP proxy in front.
- **A11** Users and miners are never deleted (out of scope), so audit foreign keys restrict deletes.
- **A12** `.env.example` ships `APP_DEBUG=false`. 404 parity does not depend on it.
