# Miner Manager

Miner Manager is a small Laravel web app for keeping track of crypto-mining machines. Users register
and sign in (with optional TOTP two-factor authentication), add miners (name, IP address, pool URL,
worker name), change the pool URL of their own miners only, with every change written to an audit
log, and upload a profile picture. This repository is the Part 1 build of the exercise.

## Requirements

- Docker only: Docker Desktop, or Docker Engine with the Compose v2 plugin (`docker compose`, not
  the old `docker-compose`).
- Docker Compose 2.17 or later (the compose file uses `depends_on.restart`, which needs 2.17;
  `run --build` needs 2.13 and `up --wait` needs 2.1.1) and Docker Engine 23 or later (BuildKit).
  Tested with Compose v5.1.0 and Engine 29.3.1. Check yours with `docker compose version`.
- No PHP, Composer, Node or database on the host. Everything builds and runs in containers.
- Internet access for the first build (Docker Hub, Packagist and npm).

## Run it

1. Get the code:

   ```sh
   git clone https://github.com/a-eslami/miner-management.git miner-management
   cd miner-management
   ```

2. Build and start the stack. `--wait` returns once both containers are healthy:

   ```sh
   docker compose up --build --wait
   ```

   The first build takes about a minute on a fast connection (it downloads the base images and the
   PHP and npm packages). Later builds use the cache. On first start the app creates its
   application key (`storage/app.key`) and the SQLite database on the `app-data` volume and runs
   the migrations. Nothing needs to be configured and there is no `.env` file to create.

3. Open <http://localhost:8000>. The port is bound to 127.0.0.1 only, so the app is not reachable
   from other machines.

4. Register an account (passwords need at least 12 characters), then add a miner. Two-factor
   authentication is optional: turn it on at <http://localhost:8000/settings/two-factor> with any
   TOTP app. There is no email verification and no password reset.

### Optional: demo data

Run this after step 2 (the stack must have started once, so the database exists):

```sh
docker compose run --rm app php artisan db:seed --class=DemoSeeder --force
```

It creates `demo@example.com` with four miners and prints a random password once. The password is
not stored anywhere else; running the command again changes nothing and prints no password. To get
a new one, reset all data (see below) and run it again.

`PerformanceSeeder` (one account with 100 miners and 10,000 audit entries) works the same way:
`docker compose run --rm app php artisan db:seed --class=PerformanceSeeder --force`.

### Changing the port

If port 8000 is already in use, pick another host port with `APP_PORT`.

bash (Linux, macOS, Git Bash):

```sh
APP_PORT=8080 docker compose up --build --wait
```

PowerShell:

```powershell
$env:APP_PORT = "8080"
docker compose up --build --wait
```

Then open <http://localhost:8080>. In bash the variable applies to that one command only, so put it
in front of every later `up` too; in PowerShell it stays set for the rest of the session.

### Stopping and resetting

```sh
docker compose down      # stop; the database, uploads and app key are kept
docker compose down -v   # stop and delete all data (database, uploads and app key together)
```

### Logs

```sh
docker compose logs -f app   # PHP and Laravel logs
docker compose logs -f web   # nginx access log
```

Security events (for example `auth.login_failed`, `miner.access_denied`, `pool_change.rate_limited`
and `upload.rejected`)
are written to the app log as one JSON line each on the `security` channel. To show only those:

```sh
docker compose logs app | grep '"channel":"security"'
```

```powershell
docker compose logs app | Select-String '"channel":"security"'
```

## Run the tests

The full suite (about 1,300 tests, roughly a minute once the image is built):

```sh
docker compose run --rm --build test
```

It works whether or not the app is running. The tests use an in-memory SQLite database, run with no
network, and never touch the app's data volume.

The two proofs the exercise asks for can be run on their own. The commands below reuse the image
that the command above built:

```sh
# A user cannot change another user's miner (refused, pool URL unchanged, no audit entry).
docker compose run --rm test php artisan test --group=req-8.1

# A PHP file renamed to .jpg is rejected and nothing is stored.
docker compose run --rm test php artisan test --group=req-8.2

# A real image with embedded PHP is rejected; hidden data a byte scan cannot see is neutralised
# by re-encoding under a server-generated name.
docker compose run --rm test php artisan test --group=req-8.3
```

Tests are grouped by acceptance criterion as `req-<id>`, for example `--group=req-2.4`;
non-functional requirements use `req-nfr<n>`, for example `--group=req-nfr5`. To list all groups:

```sh
docker compose run --rm test php artisan test --list-groups
```

Code style (Laravel Pint, check only):

```sh
docker compose run --rm test vendor/bin/pint --test
```

## How each protection works

Each part below names the code that does the work and the test group that proves it
(`docker compose run --rm test php artisan test --group=<group>`). Links with line numbers point
at the exact lines.

### 1. Accounts and sign-in

- **Only the routes the app needs.** Laravel Fortify provides sign-in, registration, sign-out,
  password confirmation and 2FA. Only two Fortify
  [`features`](config/fortify.php#L150-L159) are on: registration and two-factor authentication.
  There is no password reset, email verification, profile or password change, account deletion or
  passkey route (`req-10.8`).
- **Only the Fortify routes the pages use.** Fortify's own route file is not loaded
  ([`ignoreRoutes()`](app/Providers/FortifyServiceProvider.php#L24-L31)); the end of
  `routes/web.php` declares the 13 Fortify routes the pages use. Fortify's four JSON routes
  (`/user/two-factor-qr-code`, `/user/two-factor-secret-key`, `GET /user/two-factor-recovery-codes`
  and `/user/confirmed-password-status`) do not exist, so once 2FA is on, nothing returns the TOTP
  secret or its QR code again (`req-2.13`).
- **Password confirmation limit:** 5 attempts per minute per account
  ([`'password-confirm'`](app/Providers/AppServiceProvider.php#L196-L217); `req-10.11`). The 6th
  gets HTTP 429 before the password is checked and is logged as `auth.password_confirm_locked_out`.
  Every wrong password is logged as `auth.password_confirm_failed` with the user ID, IP and route,
  never the password ([`ConfirmPassword`](app/Actions/Fortify/ConfirmPassword.php#L26)).
- **Passwords:**
  - At least 12 characters, with a matching confirmation and no maximum length
    ([`passwordRules()`](app/Actions/Fortify/PasswordValidationRules.php#L21-L24),
    [`Password::min(12)`](app/Providers/AppServiceProvider.php#L66)).
  - Hashed with Argon2id ([`HASH_DRIVER`](config/hashing.php#L18)), which hashes the whole
    password. bcrypt would ignore everything after 72 bytes.
  - [`NotCommonPassword`](app/Rules/NotCommonPassword.php#L22) refuses any password on a bundled
    list, compared without regard to letter case. The list is
    [common-passwords.txt](resources/security/common-passwords.txt): the SecLists list of the
    1,000,000 most common passwords, cut down to its 46,146 entries of 12 or more characters
    ([source and licence](resources/security/COMMON-PASSWORDS-LICENSE.md)). It is read from
    disk; no network call is made (`req-10.9`).
- **Names:** user and miner names with control characters or bidirectional-override characters are
  refused ([`PlainText::PATTERN`](app/Rules/PlainText.php#L24), `req-10.10`).
- **Sessions:**
  - There is no "remember me". [`IgnoreRememberMe`](app/Http/Middleware/IgnoreRememberMe.php#L24-L41)
    removes the `remember` field before Fortify reads it.
  - Fortify issues a new session ID on sign-in (`req-1.8`), and sign-out ends the session
    (`req-1.9`).
- **CSRF:** every state-changing request needs a valid CSRF token. Laravel 13 normally lets a
  request through without one when the browser sends `Sec-Fetch-Site: same-origin`;
  [`RequireCsrfToken::hasValidOrigin()`](app/Http/Middleware/RequireCsrfToken.php#L26-L29) turns
  that shortcut off. It replaces the framework middleware in
  [`RequireCsrfToken::class`](bootstrap/app.php#L53-L56).
- **Failed sign-in:** the message is the same for an unknown email address and a wrong password
  (`req-1.6`).
- **Sign-in limits:** 5 attempts per minute per email address and IP address, and 20 per minute
  per IP address ([`'login'`](app/Providers/AppServiceProvider.php#L99-L117); `req-1.7`,
  `req-10.5`). A refused attempt gets HTTP 429 before the password is checked.
  - Locally, every client reaches PHP from the Docker network gateway address, so the per-IP
    limit (`req-10.5`) is in effect one limit shared by everyone using this machine's stack.
- **Logging:** failed and refused sign-ins are logged as `auth.login_failed` and
  `auth.login_locked_out`. The entry has the user ID only when the account exists; the submitted
  email address is never logged.

### 2. Two-factor authentication (TOTP)

- **Setup:**
  - The settings page `/settings/two-factor`
    ([`show()`](app/Http/Controllers/TwoFactorSettingsController.php#L31-L56)) has an Enable button.
  - Fortify then creates a secret, and the page shows a QR code and the same secret as text, in
    groups of four characters, for any authenticator app.
  - 2FA is switched on only after the user enters a valid code from the app (Fortify's
    [`'confirm' => true`](config/fortify.php#L152-L155) option; `req-2.1` to `req-2.3`).
  - Once it is on, the page shows the recovery codes.
- **Password confirmation:** opening the settings page
  ([`settings.two-factor`](routes/web.php#L56-L60)), and enabling, disabling or regenerating
  recovery codes, all need the password confirmed in the last 15 minutes
  ([`password_timeout`](config/auth.php#L116), 900 seconds; `req-2.11`).
- **Sign-in challenge:**
  - A correct password for an account with 2FA does not sign the user in. Fortify keeps the
    pending sign-in in the session and redirects to `/two-factor-challenge`.
  - That page accepts a TOTP code or a recovery code.
  - Every page that needs sign-in stays closed until the second factor is accepted (`req-2.5` to
    `req-2.7`). On success the user is signed in with a new session ID.
- **Recovery codes:**
  - Fortify creates 8. Each works once: after it is used, Fortify replaces it with a new code
    (`req-2.9`). "Regenerate" replaces the whole set.
  - Every use is logged as `auth.recovery_code_used`.
- **Encryption at rest:** the TOTP secret and the recovery codes are stored encrypted with the
  application key (Fortify's [`TwoFactorAuthenticatable`](app/Models/User.php#L26); `req-2.12`).
  The key is created on first start in `storage/app.key` on the data volume (section 9).
- **Replay guard:**
  - [`TotpReplayGuardProvider`](app/Support/TotpReplayGuardProvider.php#L11-L34) replaces Fortify's
    code checker (bound in place of Fortify's [`TwoFactorAuthenticationProvider`](app/Providers/AppServiceProvider.php#L36-L47)).
  - **Why Fortify's own checker was not enough:** it remembers each used code value for 60 seconds
    and stores the current time step, so a code that matched the next time step could be used
    again.
  - [`verify()`](app/Support/TotpReplayGuardProvider.php#L110-L144) remembers, per secret, the
    time step that the last accepted code matched, and accepts a code only if it matches a later
    step. The step is kept for 300 seconds ([`TTL`](app/Support/TotpReplayGuardProvider.php#L40)),
    longer than any code stays valid ([`WINDOW`](app/Support/TotpReplayGuardProvider.php#L37) is
    one step either side).
  - The cache key is an HMAC of the secret, so the secret cannot be read back from the cache.
  - The check runs under a lock per secret. A second request for the same account at the same
    moment is refused, not queued, so one code cannot be used twice in parallel.
  - The guard covers both the sign-in challenge and the setup confirmation (`req-2.8`,
    `req-10.3`).
- **Challenge limits:** 5 attempts per minute per pending sign-in and 20 per hour per account
  ([`'two-factor'`](app/Providers/AppServiceProvider.php#L119-L147); `req-2.10`, `req-10.4`). A
  refused attempt gets HTTP 429 before the code is checked. The hourly limit counts only failed
  challenges, so successful sign-ins never use it up.
- **Logging:**
  - Events: `auth.two_factor_failed`, `auth.two_factor_locked_out`, `auth.recovery_code_used`,
    `auth.two_factor_enabled`, `auth.two_factor_confirmed`, `auth.two_factor_disabled` and
    `auth.recovery_codes_regenerated`.
  - They are written by
    [`LogAuthenticationEvents`](app/Listeners/LogAuthenticationEvents.php) and, for a refused
    setup code,
    [`ConfirmTwoFactorAuthentication`](app/Actions/Fortify/ConfirmTwoFactorAuthentication.php).
  - Codes, secrets and passwords are never logged.

### 3. Ownership: you can only see and change your own miners

- **Owner from the session:** a new miner is always created through the signed-in user's relation
  ([`store()`](app/Http/Controllers/MinerController.php#L40-L45)), so its owner is the signed-in
  user and any `user_id` in the request is ignored. The miner list is read the same way
  ([`index()`](app/Http/Controllers/MinerController.php#L27-L32)).
- **Policy check:**
  - The miner page and the pool change route find the miner by ID, then run
    [`can:view,miner`](routes/web.php#L32-L34) or
    [`can:update,miner`](routes/web.php#L39-L41).
  - [`MinerPolicy::ownerOnly()`](app/Policies/MinerPolicy.php#L34-L44) compares the miner's
    owner with the signed-in user. For anyone else it logs `miner.access_denied` (user ID and
    miner ID) and denies with `denyAsNotFound()`.
- **Uniform 404:**
  - One renderer ([`errors.404`](bootstrap/app.php#L72-L86)) answers every 404 with the same
    page or JSON, whatever the cause.
  - So another user's miner looks exactly like a miner that does not exist, and sequential IDs
    reveal nothing (`req-4.2`).
  - The policy runs before validation and before the change, so the miner stays unchanged and no
    audit entry is written (`req-4.3`, `req-8.1`).
- **Profile pictures:** the same check applies
  ([`UserPolicy::viewProfilePicture()`](app/Policies/UserPolicy.php#L20-L23); `req-7.9`).

### 4. Pool URL rules

Adding a miner and changing its pool URL use the same rule,
[`StratumPoolUrl`](app/Rules/StratumPoolUrl.php#L21) (`req-5.6`). The rules live in
[`PoolUrl`](app/Support/PoolUrl.php#L8-L38) and are checked in this order; the first one that fails
decides the error message:

1. At most 255 bytes.
2. No whitespace (Unicode spaces included) and no control characters. A value that is not valid
   UTF-8 also fails here.
3. The form is exactly scheme `://` host `:` port, with at most one trailing `/`
   ([`PATTERN`](app/Support/PoolUrl.php#L48)).
   - The scheme is `stratum+tcp` or `stratum+ssl`, in any letter case.
   - No user name or password, no path, no query string and no fragment.
4. The host ([`isValidHost()`](app/Support/PoolUrl.php#L182-L211)) is one of:
   - an IPv6 address in square brackets;
   - an IPv4 address without leading zeros;
   - an ASCII domain name of 2 or more labels. Each label has 1–63 letters, digits or hyphens.
     The whole name has at most 253 characters, and the last label is alphabetic or `xn--`
     punycode.
5. The port is 1–65535, without a leading zero.

**How values are handled:**

- The value is validated exactly as sent: [`trimStrings`](bootstrap/app.php#L59) skips
  `pool_url`, so leading or trailing spaces are refused, not silently removed.
- The stored value is the canonical form `lower(scheme)://lower(host):port`, without the trailing
  `/` ([`analyse()`](app/Support/PoolUrl.php#L140-L179); the model's
  [`poolUrl()`](app/Models/Miner.php#L56-L61) mutator).
- "Same as the current URL" is decided on that canonical form.
- Error messages never repeat the input, because a refused URL may carry a password.

Valid:

- `stratum+tcp://pool.example.com:3333`
- `stratum+ssl://[2001:db8::1]:443`
- `stratum+tcp://192.0.2.10:4444`
- `STRATUM+TCP://Pool.Example.com:3333/`, which is stored as `stratum+tcp://pool.example.com:3333`

Invalid, with the rule that fails:

- `http://pool.example.com:3333` and `stratum+udp://pool.example.com:3333`: wrong scheme (rule 3).
- `stratum+tcp://pool.example.com`: no port (rule 3).
- `stratum+tcp://user:secret@pool.example.com:3333`: user name and password (rule 3).
- `stratum+tcp://pool.example.com:3333/path` and `stratum+tcp://pool.example.com:3333?x=1`: path
  and query (rule 3).
- `javascript:alert(1)`: not the form (rule 3).
- `stratum+tcp://2001:db8::1:443`: unbracketed IPv6 (rule 3).
- `stratum+tcp://localhost:3333`: only one label (rule 4).
- `stratum+tcp://192.168.001.1:3333`: leading zeros (rule 4).
- `stratum+tcp://pool.example.com:0`, `:65536` and `:03333`: port out of range or with a leading
  zero (rule 5).
- `" stratum+tcp://pool.example.com:3333"`, with a leading space: whitespace (rule 2).

Tests: `req-5.1` to `req-5.6`.

### 5. Rate limits

| Endpoint | Limit | Counted per | When exceeded |
|---|---|---|---|
| Sign-in, `POST /login` | 5 per minute, and 20 per minute | email address and IP address; IP address | 429; the password is not checked; `auth.login_locked_out` is logged |
| 2FA challenge, `POST /two-factor-challenge` | 5 per minute, and 20 failed per hour | pending sign-in (account); client IP when there is none | 429; the code is not checked; `auth.two_factor_locked_out` is logged |
| Pool change, `PATCH /miners/{miner}/pool-url` | 5 per minute | signed-in user | 429 with `Retry-After`; nothing changes; `pool_change.rate_limited` is logged |
| Picture upload, `POST /profile-pictures` | 10 per minute | signed-in user | 429; nothing is validated, decoded or stored; `upload.rejected` (`too_many_attempts`) is logged |
| Password confirmation, `POST /user/confirm-password` | 5 per minute | signed-in user | 429; the password is not checked; `auth.password_confirm_locked_out` is logged |

- **Where they are defined:** all five limiters are in `AppServiceProvider`:
  [`'login'`](app/Providers/AppServiceProvider.php#L99-L117),
  [`'two-factor'`](app/Providers/AppServiceProvider.php#L119-L147),
  [`'pool-change'`](app/Providers/AppServiceProvider.php#L149-L171),
  [`'profile-picture'`](app/Providers/AppServiceProvider.php#L173-L194) and
  [`'password-confirm'`](app/Providers/AppServiceProvider.php#L196-L217). Every refusal is logged by
  [`lockoutResponse()`](app/Providers/AppServiceProvider.php#L220-L236), then gets the standard 429.
- **How they are applied:** the Fortify routes at the end of `routes/web.php` use the names in the
  [`limiters`](config/fortify.php#L119-L122) setting (`throttle:login`, `throttle:two-factor`) and
  [`throttle:password-confirm`](routes/web.php#L100-L102). The app's routes apply
  [`throttle:pool-change`](routes/web.php#L39-L41) and
  [`throttle:profile-picture`](routes/web.php#L47-L49).
- **What counts for pool changes:** the pool change throttle runs before the miner is looked up,
  authorised or validated. Every request from a signed-in user counts: a 404, an invalid URL and an
  unchanged URL all count (`req-4.8`). A guest, or a request with a bad CSRF token, is refused
  earlier and is not counted.
- **Shared counters:** they live in the database cache store, so all PHP-FPM workers share them.

### 6. Audit log of pool changes

- **What one change writes:**
  [`ChangeMinerPoolUrl::handle()`](app/Actions/ChangeMinerPoolUrl.php#L32-L77) does the change and
  its audit entry in one database transaction: both are saved or neither (`req-6.2`). It:
  1. reads the miner's current pool URL from the database;
  2. writes nothing and reports "nothing changed" if the new URL is the same in canonical form;
  3. updates the miner only while its pool URL is still the value it read
     ([`->where('pool_url', $current)`](app/Actions/ChangeMinerPoolUrl.php#L53-L61)). A change made
     by another request in between is never overwritten; the user gets an error instead;
  4. inserts the entry: user, miner, old pool URL, new pool URL, client IP and the time in UTC
     (`req-6.1`).
- **Refused changes:** a refused change writes no entry (`req-6.3`). That covers a validation
  error, another user's miner, a guest, a rate-limited request and an unchanged URL.
- **Append-only (`req-6.4`):**
  - The model throws on update and delete ([`booted()`](app/Models/PoolChangeLog.php#L44-L53)).
  - Three SQLite triggers abort any UPDATE, any DELETE, and any INSERT that reuses an existing ID
    (`REPLACE INTO`), even from raw SQL
    ([`pool_change_logs_no_replace`](database/migrations/2026_12_08_000003_create_pool_change_logs_table.php#L45-L63)
    and the two before it). The REPLACE trigger only looks at IDs above 0
    ([`NEW.id > 0`](database/migrations/2026_12_08_000004_fix_pool_change_logs_no_replace_trigger.php#L24-L27)):
    SQLite gives a new row's ID as -1 inside the trigger, so a stray row with ID -1 can no longer
    block every pool change.
  - Both foreign keys are
    [`restrictOnDelete`](database/migrations/2026_12_08_000003_create_pool_change_logs_table.php#L34-L35),
    so deleting a miner or user can never cascade into the log.
  - No route edits or deletes an entry.
- **Client IP:**
  - The IP is [`$request->ip()`](app/Http/Controllers/MinerPoolUrlController.php#L31) with no
    trusted proxies. nginx passes the connecting address as
    [`REMOTE_ADDR`](docker/nginx/default.conf#L80), and an `X-Forwarded-For` header is ignored
    (`req-6.5`).
  - Locally, requests reach the containers through Docker's port forwarding, so the recorded
    address is the Docker network gateway, not `127.0.0.1` or your machine's LAN address.
- **History:** the miner page shows the miner's history newest first, 25 per page
  ([`show()`](app/Http/Controllers/MinerController.php#L48-L53); `req-6.6`).

### 7. Profile picture upload: a PHP file renamed to .jpg never runs

The layers are listed below in the design's order. At run time the Form Request (layers 1 and 3)
runs first, then `StoreProfilePicture` runs layers 2, 4 and 5. A PHP script renamed to `.jpg` is
refused by layer 3 (`mimes` finds no image in it) and would be refused again by the decode in
layer 4. Layers 1 and 2 catch other forms of the attack: a PHP file name, and PHP code inside a real
image (layer 2 looks for `<?php` and the phar stub, not the short `<?=` tag, which turns up by chance
in compressed image data). Layers 5 and 6 and the server layer make sure that even a file that got
through could never run.

1. **File name.** [`NotPhpFileName`](app/Rules/NotPhpFileName.php#L22-L51) refuses a client file
   name ending in `.php`, `.php3` to `.php8`, `.phtml` or `.phar`, in any letter case, even when
   the content is a real image.
   - It also checks the name with trailing dots and spaces removed, and the name cut at a NUL byte
     (`shell.php.`, `shell.php\0.jpg`).
   - The name can only cause a rejection; it is never used for anything else (`req-7.11`).
2. **PHP code in the bytes.**
   [`ImageSanitizer::assertNoPhpCode()`](app/Support/ImageSanitizer.php#L60-L67) refuses the
   upload if its raw bytes contain `<?php` (any letter case) or a `__halt_compiler` phar stub. It
   runs before anything decodes the file, even for a valid image named `photo.jpg` (`req-7.12`).
3. **Form Request rules.**
   [`UpdateProfilePictureRequest::rules()`](app/Http/Requests/UpdateProfilePictureRequest.php#L62-L79)
   applies, in order: `bail`, `required`, `file`, `NotPhpFileName`, `max:2048`,
   `mimes:jpg,jpeg,png,webp`, [`ReadableImageHeader`](app/Rules/ReadableImageHeader.php#L22) and
   `dimensions:max_width=4000,max_height=4000`.
   - `ReadableImageHeader` refuses a file that only starts like an image (its header cannot be
     read) with the image-type message, logged as `undecodable`, instead of the pixel-size message.
   - `mimes` and `dimensions` read the file content (finfo and the image header), never the name
     or the browser's content type (`req-7.2`).
   - A PHP script renamed to `.jpg` is refused here: its content is not an image (`req-8.2`).
4. **Decode and re-encode.**
   [`ImageSanitizer::toWebp()`](app/Support/ImageSanitizer.php#L77-L126):
   - reads only the header first: the type must be JPEG, PNG or WebP and each side 1–4000 px,
     before any pixel is decoded;
   - decodes with that format's own GD loader
     ([`LOADERS`](app/Support/ImageSanitizer.php#L47-L51)), never `imagecreatefromstring()`, and
     refuses the file on any decoder warning;
   - copies the pixels onto a new canvas of at most 512 × 512 px and encodes a new WebP.
   - Only pixels survive. EXIF data (including GPS location), comments, trailing bytes and
     payloads a byte scan cannot see, such as PHP compressed inside a PNG `zTXt` chunk, are left
     behind (`req-7.5`, `req-8.3`).
5. **Private storage under a random name.**
   [`StoreProfilePicture::handle()`](app/Actions/StoreProfilePicture.php#L49-L86) writes only the
   new WebP, under [`Str::random(40)`](app/Actions/StoreProfilePicture.php#L64) plus `.webp`.
   - The file goes on the private [`profile_pictures`](config/filesystems.php#L50-L56) disk
     (`storage/app/private/profile-pictures`), which is outside `public/` and has no URL.
   - The user record is updated in a transaction, and the previous picture's file is deleted after
     the commit (`req-7.10`).
   - The client file name and any guessed extension never reach the file system (`req-7.6`,
     `req-7.7`).
6. **Serving the picture.** Pictures are served only through `GET /profile-pictures/{user}`, and
   only to their owner ([`UserPolicy::viewProfilePicture()`](app/Policies/UserPolicy.php#L20-L23);
   anyone else gets the uniform 404). The response has fixed headers
   ([`ProfilePictureController::HEADERS`](app/Http/Controllers/ProfilePictureController.php#L33-L40)):
   - `Content-Type: image/webp`;
   - `X-Content-Type-Options: nosniff`;
   - `Content-Security-Policy: default-src 'none'; sandbox`;
   - `Content-Disposition: inline` with a server-chosen file name;
   - `Cache-Control: private, no-store`;
   - `Cross-Origin-Resource-Policy: same-origin`.

   So the browser can only ever treat the picture as an image (`req-7.8`, `req-10.7`).

**Server layer.**

- nginx sends every dynamic request to PHP-FPM with a fixed
  [`SCRIPT_FILENAME`](docker/nginx/default.conf#L63-L69), `public/index.php`; the URL never
  chooses which PHP file runs.
- Any path ending in [`php|phar|phtml`](docker/nginx/default.conf#L92-L95) returns 404, and so
  does everything under [`/storage/`](docker/nginx/default.conf#L102-L106).
- The web image contains no PHP files ([`find public`](Dockerfile#L118-L121)) and no `storage/`.
- In the app container the code, `public/` included, is owned by root and read-only to the PHP
  user ([`chown root:root`](Dockerfile#L133-L143)), and the root filesystem is read-only. Only
  `storage/` (the data volume) and `/tmp` are writable, and no URL leads to either.
- PHP-FPM runs only `.php` scripts
  ([`security.limit_extensions`](docker/php/fpm-pool.conf#L28)).

**Tests that prove it:**

- `req-8.2`: a PHP script renamed to `.jpg` is rejected, and nothing is stored.
- `req-8.3`: a real image with embedded PHP is rejected, and a payload hidden from the byte scan
  is neutralised by re-encoding under a server-generated name.
- `req-7.11`: PHP file names.
- `req-7.12`: PHP code in the bytes.
- `req-7.5`: the stored file is a new image without EXIF or GPS data.

### 8. Security headers, outbound calls and logging

- **Headers on every response:** [`SecurityHeaders`](app/Http/Middleware/SecurityHeaders.php#L17)
  is first in the global middleware stack ([`prepend(SecurityHeaders::class)`](bootstrap/app.php#L46)), so error
  pages get the headers too.
  - Fixed headers: `X-Content-Type-Options: nosniff`,
    `Referrer-Policy: strict-origin-when-cross-origin` and `X-Frame-Options: DENY`
    ([`HEADERS`](app/Http/Middleware/SecurityHeaders.php#L27-L31)).
  - A strict CSP with no `unsafe-inline` or `unsafe-eval`
    ([`CONTENT_SECURITY_POLICY`](app/Http/Middleware/SecurityHeaders.php#L23-L24)). Scripts and
    styles come from the app's own origin only, and `img-src data:` is allowed for the 2FA QR code.
    The CSP is left out only with `APP_DEBUG=true`, which the developer overlay sets.
  - Pages for a signed-in user get
    [`no-store`](app/Http/Middleware/SecurityHeaders.php#L56-L58), so the browser does not keep
    them (`req-nfr2`, `req-nfr10`).
- **No outbound calls:** the app container is attached only to the `backend` network, which is
  [`internal: true`](docker-compose.yml#L106-L109), so PHP has no route out. Nothing calls an
  external service: there is no Have I Been Pwned lookup and no third-party fonts or scripts.
- **Logging:**
  - [`SecurityLog`](app/Support/SecurityLog.php#L28) writes each security event as one JSON line
    on the [`'security'`](config/logging.php#L139-L148) channel.
  - Each line holds: event name, user ID, client IP, route name, HTTP method, a fixed reason code
    and, where relevant, the miner ID.
  - Nothing from the request body, headers, cookies or session is logged: no passwords, codes,
    email addresses or file names (`req-nfr5`, `req-nfr11`).

### 9. Container hardening

- **Non-root:** the app runs as the user `app`, and nginx is the unprivileged image (uid 101).
- **Locked-down containers:** the app and web containers have a read-only root filesystem
  ([`read_only`](docker-compose.yml#L55)) and drop all Linux capabilities with no-new-privileges
  set ([`cap_drop`](docker-compose.yml#L24-L27)). Their logs are rotated.
- **Local only:** the port is published on [`127.0.0.1`](docker-compose.yml#L72) only.
- **Pinned images:** every base image is pinned by digest
  ([the `ARG` and `FROM` lines](Dockerfile#L14-L18)).
- **Small runtime image:** the app image has no compiler toolchain, no Composer, no curl and no
  tests, checked when the image is built ([`for tool in gcc cc g++ make curl`](Dockerfile#L64-L66),
  [`test ! -e tests`](Dockerfile#L137)).
- **nginx:** a request with any `Host` other than `localhost` or `127.0.0.1` gets no answer
  ([`return 444`](docker/nginx/default.conf#L26-L32)), and nginx's own error pages
  ([`error_page`](docker/nginx/default.conf#L47-L53)) carry a Content Security Policy
  ([`Content-Security-Policy`](docker/nginx/static-headers.conf#L7)).
- **Application key:**
  - The entrypoint ([`APP_KEY_FILE`](docker/entrypoint.sh#L20-L34)) creates the key on first start
    from 32 random bytes, in `storage/app.key` on the data volume, and never overwrites it.
  - It is not in the repository, the image or the compose file, and there is no `.env`.
- **Isolated tests:** the test container has no network and no data volume.

## Privacy notes

- **Audit IP addresses are personal data (P4).**
  - Each audit entry keeps the client IP address, so an owner can see where a change came from.
  - In this demo the entries are kept forever, and locally the address is the Docker gateway
    anyway (section 6).
  - In production: set a retention period, after which the address is pseudonymised (for example
    truncated or replaced by a keyed hash), and state both in the privacy notice.
- **A worker name may contain a wallet address (P6).** Some pools use `wallet.worker` as the worker
  name. The app shows worker names only to the miner's owner and never logs them, but they should
  be treated as personal data.
- **No account deletion or data export (P8).** Both were out of scope for this exercise. Production
  would need:
  - erasure: the account, the picture file and the sessions deleted, and the user's audit entries
    pseudonymised rather than deleted, because the log is append-only;
  - an export of the user's data;
  - a privacy notice;
  - a retention policy for accounts, audit entries and logs.
- **Logs:**
  - Container logs hold IP addresses and user IDs, and are rotated (3 files of 10 MB per
    container).
  - The email address of a failed sign-in for an unknown account is never logged.

## Known limits (accepted for this local demo)

These were accepted for the local demo (design.md "Accepted risks"). Each line also says what
production would do.

- **RR1:** the session cookie has no `Secure` flag or `__Host-` prefix, because the app runs on
  http://localhost. Production: HTTPS and `SESSION_SECURE_COOKIE=true`.
- **RR2:** registration reveals whether an email address is already registered (`req-1.2`; the
  ASVS requirement against this, 6.3.8, is level 3). Production, if needed: email-based sign-up
  that answers the same way in both cases.
- **RR3:** locally, audit IP addresses are the Docker gateway, and audit entries are kept forever.
  Production: a trusted proxy list, so the real client address is recorded, and a retention
  period.
- **RR4:** anyone with access to the host can edit the SQLite audit rows; there is no hash chain.
  Production: a database server with separate permissions, or a hash-chained or external
  write-once log.
- **RR5:** with a TOTP window of one step either side, a code is valid for about 90 seconds (ASVS
  6.5.5 asks for 30 seconds at level 2). Replay is still refused (`req-10.3`). Production: window 0
  if users' clocks allow it.
- **RR6:** uploads above 12 MB get nginx's 413 page, with no field error and no log entry carrying
  a user ID. Production: a friendlier 413 page, and a client-side size check.
- **RR7:** no personal-data export or erasure (out of scope; see Privacy notes).
- **RR8:** the Debian base image has packages with known vulnerabilities and no upstream fix yet:
  libxml2 (CVE-2026-6653, critical) and some high ones in util-linux, sqlite (FTS5 and the session
  extension) and curl. None is reachable here: the app parses no XML, uses no FTS5 or sessions
  extension, and makes no outbound calls. They are checked again at each base-image refresh.
  Production: the same review, and a rebuild as soon as fixes ship.

## Troubleshooting

- **Port already in use** (`docker compose up` fails with "port is already allocated" or "ports
  are not available"): use another port as shown in [Changing the port](#changing-the-port).
- **Two-factor codes are always rejected:** TOTP depends on the clock, and the Docker Desktop VM
  clock can drift, for example after the computer sleeps. Compare the container clock with the
  host clock:

  ```sh
  docker run --rm alpine date -u
  ```

  If it is off by more than about 30 seconds, restart Docker Desktop (on Windows with WSL 2,
  `wsl --shutdown` and then start Docker Desktop again).
- **Expected log noise:** at start the app log shows four FPM `NOTICE` lines: two saying the
  `user` and `group` directives are ignored (FPM runs as a non-root user, which is intended), then
  `fpm is running` and `ready to handle connections`. For larger picture uploads only, nginx logs
  `a client request body is buffered to a temporary file`. None of these is an error.
- **Line endings on Windows:** `.gitattributes` keeps the container files (entrypoint, Dockerfile,
  compose files) on LF. If the build stops with `docker/entrypoint.sh has CRLF line endings`, the
  files were converted to CRLF by some other tool; clone again with git.

## Development

Optional, and the only part that needs anything besides Docker (Node 24 on the host for the Vite
dev server). `docker-compose.dev.yml` is a developer overlay that bind-mounts the working tree and
turns on debug mode. It is never loaded automatically; enable it for the current shell:

```powershell
$env:COMPOSE_FILE = "docker-compose.yml;docker-compose.dev.yml"   # PowerShell
```

```sh
export COMPOSE_FILE=docker-compose.yml:docker-compose.dev.yml      # bash on Linux or macOS
```

On Windows the separator is `;` in every shell (in Git Bash: `export
COMPOSE_FILE='docker-compose.yml;docker-compose.dev.yml'`).

The full list of steps (composer install into the bind mount, `npm run dev`, user IDs on Linux) is
at the top of [docker-compose.dev.yml](docker-compose.dev.yml). Tests always run inside the `test`
container (`docker compose run --rm test`); with the overlay enabled they run against the working
tree.

## Code review exercise (Part 2)

The list of problems in the two given controller methods, and a fixed version of each, is in
[docs/code-review.md](docs/code-review.md).

## Deploying to a fresh Ubuntu server (Part 3)

This is how I would run this app in production on a fresh Ubuntu 24.04 LTS server. The app already
runs in Docker, so the host only needs Docker, a TLS reverse proxy and a firewall.

- **Base system.**
  - Create a non-root admin user with SSH key login.
  - Turn off password and root SSH login.
  - Turn on `unattended-upgrades` for security updates.
- **Firewall.** `ufw default deny incoming`, then allow only SSH (ideally from known IPs only),
  80 and 443. Also add `fail2ban` for SSH. The app stack itself listens only on `127.0.0.1`, so
  it is never reachable from outside directly.
- **App (PHP and its web server).**
  - Install Docker Engine from Docker's own apt repository.
  - Clone the repository and run `docker compose up --build --wait`. That brings up PHP 8.4-FPM
    (read-only, non-root) and nginx, as on a laptop.
  - For production, set `APP_URL=https://your-domain` and `SESSION_SECURE_COOKIE=true`.
  - Trust only the host proxy's address, so the audit log records real client IPs (RR3).
- **Web server and SSL.**
  - Host nginx is the only public listener: ports 80 and 443, proxying to `127.0.0.1:8000`.
  - Use a Let's Encrypt certificate from `certbot --nginx`, which renews automatically through
    its systemd timer.
  - Redirect HTTP to HTTPS, add HSTS, set `client_max_body_size 12m`, and turn off
    `server_tokens`.
- **Monitoring.**
  - An uptime check on `/up`.
  - Container logs, including the JSON security events, shipped off the host.

**Backups that someone with access to the web server cannot read or delete.**

- **What to back up:**
  - the SQLite database, as a consistent snapshot taken with `sqlite3 … ".backup"` (or
    `VACUUM INTO`) from the app container;
  - `storage/app/private` (the pictures);
  - `storage/app.key`. Without the key, the encrypted 2FA secrets cannot be restored.
- **Cannot read:** each backup is encrypted on the server with
  [age](https://github.com/FiloSottile/age) to a public key. The private key never touches the
  server; it lives offline or in a password manager. Someone who takes over the web server can
  create new backups but cannot decrypt old ones.
- **Cannot delete (push model):** upload to an S3-compatible bucket with versioning and
  Object Lock in compliance mode, for example 30 days. The server's access key may only
  `PutObject`: no `Get`, `List` or `Delete`. A lifecycle rule handles retention, not the server.
- **Alternative (pull model):** a separate backup host pulls the encrypted file over SSH with a
  forced-command, read-only key. The web server then holds no credentials for the backup storage
  at all.
- **Prove it works:**
  - a nightly systemd timer;
  - an alert if the newest backup is older than 26 hours;
  - a restore test into a throwaway container every month.

## AI workflow (Part 4)

- **Tool:** [Claude Code](https://claude.com/claude-code) (Claude Opus 5.5), used in a spec-first
  workflow. One lead session wrote the requirements, design and task list, and I approved each
  phase. Specialist agents implemented the tasks: backend, test, DevOps, CI/CD and security. A
  separate code-review agent and a security agent checked the work at each gate. I approved every
  install, image pull, commit and push.
- **One thing it got wrong:**
  - The AI wrote the CI secret-scan job (detect-secrets) with an allow-list of known false
    positives, which are test passwords and example URLs like `user:secret@pool`.
  - It built that list from a scan run on my Windows machine and assumed that CI would see the
    same findings.
  - It did not. The first GitHub Actions run of `security-gate` failed: on Linux, detect-secrets
    reported 10 more findings than the local scan.
- **How I caught it:**
  - The required `security-gate` job failed on the very first push. I read the file and line for
    each finding in the run's annotations.
  - All 10 were fixed test values: example passwords and validation messages in the registration
    tests, the invalid `user:secret@` pool-URL examples, and the commit ID of the password list.
    None was a real secret.
  - They were added to the allow-list, and the next run passed.
  - Lesson: a check that matters has to be proven in the environment where it runs, not only in
    the one where it was written.

## Where the spec lives

The app was written spec-first (Kiro-style): steering documents, then requirements, design and a
task list. The `.kiro/` folder is part of the repository but is not copied into the Docker images.

- Steering: [product](.kiro/steering/product.md), [tech](.kiro/steering/tech.md),
  [structure](.kiro/steering/structure.md), [security](.kiro/steering/security.md)
- Spec: [requirements](.kiro/specs/miner-management/requirements.md),
  [design](.kiro/specs/miner-management/design.md),
  [tasks](.kiro/specs/miner-management/tasks.md)
