# Requirements: Miner management (Part 1 build)

## Introduction
A signed-in user manages their own cryptocurrency mining machines ("miners"): they add miners and point them at a mining pool. Because the app is judged on security, every requirement below has a matching automated test: accounts can use TOTP two-factor sign-in, only a miner's owner can change it, pool URLs are validated and rate-limited, every pool change is audited, and a disguised script uploaded as a profile picture can never run. Success means a reviewer can clone the public repository, start the app and run the passing test suite with Docker only, and find each protection explained in the README. Context: [product.md](../../steering/product.md).

Terms used below:
- **Owner**: the user who created a miner.
- **Valid pool URL**: a URL that meets every rule in Requirement 5.
- **Allowed image**: a file that decodes as a JPEG, PNG or WebP image.

## Requirements

### Requirement 1: Registration, sign-in and sign-out
**User story:** As a miner owner, I want to create an account and sign in, so that only I can see and change my miners.

#### Acceptance criteria
1.1 WHEN a visitor submits the registration form with a name, an email address not already registered, and a password with matching confirmation that meets the password policy THE SYSTEM SHALL create the account and sign the new user in.
1.2 IF the submitted email address is already registered THEN THE SYSTEM SHALL reject the registration with a validation error and create no account.
1.3 IF the submitted password is shorter than 12 characters THEN THE SYSTEM SHALL reject the registration with a validation error.
1.4 IF the password confirmation does not match the password THEN THE SYSTEM SHALL reject the registration with a validation error.
1.5 WHEN a user without 2FA enabled submits a correct email address and password THE SYSTEM SHALL sign the user in.
1.6 IF the email address or password is wrong THEN THE SYSTEM SHALL refuse sign-in with the same message whether or not the email address is registered.
1.7 IF more than 5 sign-in attempts are made for the same email address from the same IP address within 1 minute THEN THE SYSTEM SHALL refuse further attempts for that email and IP pair until the minute has passed, without checking the password.
1.8 WHEN a user signs in THE SYSTEM SHALL issue a new session identifier.
1.9 WHEN a signed-in user signs out THE SYSTEM SHALL end the session so the old session cookie no longer grants access.
1.10 IF a visitor who is not signed in requests any miner or profile page THEN THE SYSTEM SHALL redirect them to the sign-in page.

### Requirement 2: Two-factor authentication (TOTP)
**User story:** As a miner owner, I want to protect my account with an authenticator app, so that a stolen password alone cannot open it.

#### Acceptance criteria
2.1 WHEN a signed-in user starts 2FA setup THE SYSTEM SHALL show a QR code and the same secret key as text for an authenticator app.
2.2 WHEN the user submits a valid current TOTP code during setup THE SYSTEM SHALL enable 2FA for the account.
2.3 IF the code submitted during setup is invalid THEN THE SYSTEM SHALL keep 2FA disabled and show an error.
2.4 WHEN 2FA is enabled THE SYSTEM SHALL show the user a set of single-use recovery codes.
2.5 WHILE a user has 2FA enabled, WHEN they submit a correct email address and password THE SYSTEM SHALL ask for a TOTP code or a recovery code before signing them in.
2.6 WHILE a sign-in is waiting for the second factor THE SYSTEM SHALL refuse access to every page that requires sign-in.
2.7 IF the TOTP code or recovery code submitted at the challenge is invalid THEN THE SYSTEM SHALL refuse sign-in.
2.8 IF a TOTP code that has already been used to sign in is submitted again THEN THE SYSTEM SHALL refuse it.
2.9 WHEN a user signs in with a recovery code THE SYSTEM SHALL invalidate that recovery code.
2.10 IF more than 5 challenge attempts are made for the same pending sign-in within 1 minute THEN THE SYSTEM SHALL refuse further attempts until the minute has passed.
2.11 WHEN a user asks to enable 2FA, disable 2FA or regenerate recovery codes THE SYSTEM SHALL require them to have confirmed their password within the last 15 minutes.
2.12 THE SYSTEM SHALL store the TOTP secret and the recovery codes encrypted, so the database never holds them in plain text.
2.13 WHILE a user has 2FA enabled (confirmed) THE SYSTEM SHALL offer no way to retrieve the TOTP secret or its QR code again, through any page or endpoint.

### Requirement 3: Add and list miners
**User story:** As a miner owner, I want to register my machines with their pool settings, so that I keep track of where each one mines.

#### Acceptance criteria
3.1 WHEN a signed-in user submits a name, IP address, pool URL and worker name that are all valid THE SYSTEM SHALL create a miner owned by that user and show it in their miner list.
3.2 THE SYSTEM SHALL set a new miner's owner to the signed-in user and ignore any owner identifier sent in the request.
3.3 IF the name is empty or longer than 100 characters THEN THE SYSTEM SHALL reject the miner with a validation error.
3.4 IF the IP address is not a valid IPv4 or IPv6 address THEN THE SYSTEM SHALL reject the miner with a validation error.
3.5 IF the pool URL is not a valid pool URL THEN THE SYSTEM SHALL reject the miner with a validation error.
3.6 IF the worker name is empty, longer than 64 characters, or contains characters other than letters, digits, dot, underscore and hyphen THEN THE SYSTEM SHALL reject the miner with a validation error.
3.7 WHEN a signed-in user opens their miner list THE SYSTEM SHALL show only the miners they own.
3.8 WHILE a user owns no miners THE SYSTEM SHALL show an empty state with a link to add a miner.
3.9 WHILE a user owns more than 25 miners THE SYSTEM SHALL split the list into pages of 25.

### Requirement 4: Change the pool URL of an owned miner
**User story:** As a miner owner, I want to move one of my miners to another pool, so that it mines where I choose.

#### Acceptance criteria
4.1 WHEN the owner submits a valid pool URL that differs from the current one THE SYSTEM SHALL save it as the miner's pool URL and confirm the change to the user.
4.2 IF a signed-in user requests to view or change a miner they do not own THEN THE SYSTEM SHALL respond with 404 Not Found, the same response as for a miner that does not exist.
4.3 IF a signed-in user submits a pool change for a miner they do not own THEN THE SYSTEM SHALL leave that miner unchanged.
4.4 IF a visitor who is not signed in submits a pool change THEN THE SYSTEM SHALL redirect them to the sign-in page and leave the miner unchanged.
4.5 WHEN a pool change request also contains other fields (name, IP address, worker name, owner) THE SYSTEM SHALL ignore those fields and change only the pool URL.
4.6 IF the submitted pool URL is not a valid pool URL THEN THE SYSTEM SHALL reject the change with a validation error and keep the current pool URL.
4.7 IF the submitted pool URL is the same as the current one THEN THE SYSTEM SHALL make no change and tell the user that nothing changed.
4.8 IF a user sends more than 5 pool change requests within 1 minute THEN THE SYSTEM SHALL answer further requests from that user with HTTP 429 Too Many Requests and make no change until the minute has passed. Every request to the pool change endpoint counts, whether or not it succeeds. Requests refused for a missing or invalid CSRF token, or sent by a visitor who is not signed in, cannot be tied to a user and are not counted.

### Requirement 5: Pool URL rules
**User story:** As a miner owner, I want the app to catch a mistyped or unsafe pool address, so that my miner is never pointed at something that is not a stratum pool.

#### Acceptance criteria
5.1 THE SYSTEM SHALL accept a pool URL only if its scheme is `stratum+tcp` or `stratum+ssl`, compared without regard to letter case, and SHALL store the scheme in lower case.
5.2 IF the pool URL has no host, or the host is not a valid domain name, IPv4 address or bracketed IPv6 address THEN THE SYSTEM SHALL reject it.
5.3 IF the pool URL has no port, or the port is not a whole number from 1 to 65535 THEN THE SYSTEM SHALL reject it.
5.4 IF the pool URL contains a user name or password, a path other than empty or `/`, a query string or a fragment THEN THE SYSTEM SHALL reject it.
5.5 IF the pool URL contains whitespace or control characters, or is longer than 255 characters THEN THE SYSTEM SHALL reject it.
5.6 THE SYSTEM SHALL apply the same pool URL rules when a miner is added and when its pool URL is changed.

Examples: `stratum+tcp://pool.example.com:3333` and `stratum+ssl://[2001:db8::1]:443` are valid; `http://pool.example.com:3333`, `stratum+udp://pool.example.com:3333`, `stratum+tcp://pool.example.com`, `stratum+tcp://user:secret@pool.example.com:3333` and `javascript:alert(1)` are not.

### Requirement 6: Audit log of pool changes
**User story:** As a miner owner, I want every pool change recorded, so that I can see who moved a miner, when, and from where.

#### Acceptance criteria
6.1 WHEN a pool URL change is saved THE SYSTEM SHALL write one audit entry holding the user who made the change, the miner, the time in UTC, the old pool URL, the new pool URL and the client IP address.
6.2 IF the pool change or its audit entry cannot be saved THEN THE SYSTEM SHALL save neither.
6.3 IF a pool change is rejected (validation error, not the owner, not signed in, rate limited, or unchanged URL) THEN THE SYSTEM SHALL write no audit entry.
6.4 THE SYSTEM SHALL offer no way to edit or delete an audit entry, and any attempt to update or delete one through the application code SHALL fail.
6.5 IF a request carries an `X-Forwarded-For` header and does not come from a proxy configured as trusted THEN THE SYSTEM SHALL record the address of the connecting client, not the header value.
6.6 WHEN the owner opens one of their miners THE SYSTEM SHALL show that miner's pool change history (time, old pool URL, new pool URL, IP address), newest first.

### Requirement 7: Profile picture upload
**User story:** As a miner owner, I want to upload a profile picture, so that my account is recognisable, without the upload ever being a way to run code on the server.

#### Acceptance criteria
7.1 WHEN a signed-in user uploads an allowed image of at most 2 MB and at most 4000 × 4000 pixels THE SYSTEM SHALL save it as their profile picture and show it on their profile page and in the navigation.
7.2 THE SYSTEM SHALL decide whether a file is an allowed image by decoding its content, not by its file name, extension or the content type sent by the browser. (A file name can only cause a rejection, never an acceptance; see 7.11.)
7.3 IF the uploaded file cannot be decoded as an allowed image (for example a PHP script renamed to `.jpg`) THEN THE SYSTEM SHALL reject it with a validation error and store nothing.
7.4 IF the uploaded file is larger than 2 MB or larger than 4000 × 4000 pixels THEN THE SYSTEM SHALL reject it with a validation error and store nothing. Requests larger than 12 MB are refused by the web server with HTTP 413 before they reach the application.
7.5 WHEN an upload is accepted THE SYSTEM SHALL store a newly encoded copy of the image instead of the uploaded bytes, so that data hidden in the original (such as embedded PHP code or EXIF metadata including location) is not kept.
7.6 THE SYSTEM SHALL name each stored picture with a random server-generated name and an extension that matches the format the server encoded, never using the uploaded file name or extension.
7.7 THE SYSTEM SHALL store profile pictures outside the web server's public directory, so the web server never serves or executes them by their storage path.
7.8 WHEN a signed-in user requests their own profile picture THE SYSTEM SHALL return it with an image content type and the header `X-Content-Type-Options: nosniff`.
7.9 IF a signed-in user requests another user's profile picture THEN THE SYSTEM SHALL respond with 404 Not Found.
7.10 WHEN a user uploads a new profile picture THE SYSTEM SHALL delete the stored file of their previous picture.
7.11 IF the uploaded file's name ends in a PHP-executable extension (`.php`, `.php3` to `.php8`, `.phtml` or `.phar`, in any letter case) THEN THE SYSTEM SHALL reject it with a validation error and store nothing, even when its content is a valid image.
7.12 IF the uploaded file's bytes contain PHP code (`<?php` in any letter case, or a `__HALT_COMPILER` phar stub) THEN THE SYSTEM SHALL reject it with a validation error and store nothing, even when the file is a valid image with an allowed name such as `photo.jpg`.

### Requirement 8: Automated proof
**User story:** As a reviewer, I want tests that prove the two hardest security claims, so that I don't have to take them on trust.

#### Acceptance criteria
8.1 THE test suite SHALL include a feature test showing that a signed-in user's attempt to change another user's miner is refused, the miner's pool URL is unchanged, and no audit entry is written.
8.2 THE test suite SHALL include a feature test showing that a PHP script renamed to `.jpg` is rejected and no file is stored.
8.3 THE test suite SHALL include a feature test showing that a real image carrying embedded PHP code and named `.jpg` is rejected and nothing is stored (7.12), and a feature test showing that a real image whose hidden data is invisible to that byte scan (for example a marker compressed inside a PNG `zTXt` chunk) is neutralised: the stored file is a re-encoded image with a server-generated name that does not contain the hidden data.
8.4 THE test suite SHALL cover every acceptance criterion in Requirements 1–7, 8.1–8.3 and 10 with at least one automated test; 8.4, 8.5, Requirement 9, NFR-6 and NFR-8 SHALL be covered by automated structural checks plus the review checklist run at the verification gate.
8.5 THE test suite SHALL run on a clean checkout with the single command documented in the README and pass.

### Requirement 9: README for reviewers
**User story:** As a reviewer, I want one document that shows me how to run the app and where each protection lives, so that I can judge the work quickly.

#### Acceptance criteria
9.1 THE README SHALL give step-by-step instructions to start the app and run the tests on a clean machine that has only Docker installed.
9.2 THE README SHALL explain how 2FA works in the app: setup, the sign-in challenge and recovery codes.
9.3 THE README SHALL explain each layer of the upload protection, with links to the code that implements it.
9.4 THE README SHALL describe the ownership check, the pool URL rules, the rate limit and the audit log, with links to the code that implements each.

### Requirement 10: Security hardening
**User story:** As a reviewer, I want the app hardened beyond the brief's minimum, so that the security claims hold against realistic attacks and not only in tests.

#### Acceptance criteria
10.1 THE shipped Docker configuration SHALL run the app with debug mode off, the `database` cache store, the `file` session driver, and an application key created on first start and stored outside the repository; `.env.example` SHALL carry the same values with an empty `APP_KEY`.
10.2 IF an unhandled exception occurs WHILE debug mode is off THEN THE SYSTEM SHALL return a generic error page that contains no exception message, stack trace, SQL, file path or configuration value.
10.3 WHEN THE SYSTEM accepts a TOTP code (setup confirmation or sign-in challenge) THE SYSTEM SHALL record, for that account, the time step the code matched, and IF a later code for that account matches the same or an earlier time step THEN THE SYSTEM SHALL refuse it.
10.4 IF more than 20 invalid second-factor codes are submitted for one account within 1 hour THEN THE SYSTEM SHALL refuse further challenge attempts for that account until the hour has passed, without checking the code.
10.5 IF more than 20 sign-in attempts come from one client IP address within 1 minute, across any email addresses, THEN THE SYSTEM SHALL refuse further sign-in attempts from that address until the minute has passed, without checking the password.
10.6 IF a user sends more than 10 profile picture uploads within 1 minute THEN THE SYSTEM SHALL answer further uploads from that user with HTTP 429 and decode or store nothing until the minute has passed.
10.7 WHEN THE SYSTEM returns a profile picture THE SYSTEM SHALL also send `Content-Security-Policy: default-src 'none'; sandbox`, `Content-Disposition: inline` with a server-generated file name, `Cache-Control: private, no-store` and `Cross-Origin-Resource-Policy: same-origin`.
10.8 THE SYSTEM SHALL register no account route beyond those needed by Requirements 1, 2 and 7. In particular there SHALL be no account deletion, profile or email change, password change, password reset, email verification or passkey route.
10.9 IF a submitted password is on the application's bundled list of common passwords THEN THE SYSTEM SHALL reject the registration with a validation error, without making any network call.
10.10 IF a user name or miner name contains control characters or bidirectional-override characters THEN THE SYSTEM SHALL reject it with a validation error.
10.11 IF more than 5 password confirmations are attempted for one account within 1 minute THEN THE SYSTEM SHALL refuse further attempts until the minute has passed, without checking the password, AND every failed password confirmation SHALL be written to the security log (user ID, IP, route; never the password).

## Non-functional requirements
- NFR-1 (security): Every state-changing form and endpoint SHALL require a valid CSRF token. Passwords SHALL be stored only as Argon2id hashes, so that passwords longer than 72 bytes are checked in full. Session cookies SHALL be HttpOnly and SameSite=Lax. User-supplied text SHALL always be escaped when shown.
- NFR-2 (security headers): Every HTML response SHALL send `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, and SHALL forbid framing by other sites (`X-Frame-Options: DENY` or CSP `frame-ancestors 'none'`).
- NFR-3 (secrets): The repository SHALL contain no secrets: no `.env` file, application key, password or token. `.env.example` holds placeholders only, and the application key is generated during setup.
- NFR-4 (privacy): The app SHALL store only the personal data listed in [product.md](../../steering/product.md). Stored profile pictures SHALL carry no EXIF metadata. Logs SHALL never contain passwords, TOTP codes or secrets, recovery codes, session IDs or uploaded file contents.
- NFR-5 (observability): The app SHALL write a log entry (user ID, IP address, route, reason) for each denied access to another user's miner, each rate-limit refusal on the pool change endpoint, and each rejected upload.
- NFR-6 (accessibility): Every page SHALL meet WCAG 2.2 AA. In particular, every input has a visible label, validation errors are announced and linked to their field, everything works with the keyboard alone, focus is visible, and the 2FA QR code has its secret key as text.
- NFR-7 (performance): With 100 miners and 100 audit entries per miner in the database, the miner list and miner pages SHALL respond in under 500 ms, measured by an automated feature test inside the test container (server-side time, median of 5 requests after one warm-up).
- NFR-8 (portability): Starting the app and running the tests SHALL need only Docker (Docker Desktop or Docker Engine with Compose v2), with no PHP, Composer or database installed on the host.
- NFR-9 (code quality): The code SHALL pass Laravel Pint with the default preset.
- NFR-10 (browser hardening): Every HTML response SHALL send a Content-Security-Policy that includes at least `default-src 'self'; script-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'`, with neither `'unsafe-inline'` nor `'unsafe-eval'` in `script-src`. Responses to signed-in users SHALL send `Cache-Control: no-store`. Pages SHALL load no resource from another origin.
- NFR-11 (authentication events): THE SYSTEM SHALL write a security log entry (event, user ID when the account exists, client IP, route, UTC time) for each failed sign-in, sign-in lockout, failed second-factor attempt, sign-in with a recovery code, 2FA enabled or disabled, and recovery-code regeneration. Entries SHALL NOT contain a password, code, secret, session ID or the submitted email of an unknown account, and SHALL use a structured format in which user input cannot start a new log line.
- NFR-12 (container and supply chain): The Compose file SHALL publish the app port on 127.0.0.1 only. App processes SHALL run as a non-root user, with no privileged mode, host network or Docker socket mount. Every Docker base image SHALL be pinned by digest. `composer.lock` and `package-lock.json` SHALL be committed. Setup SHALL run no remote install script. The runtime image SHALL contain no compiler toolchain (gcc, make and similar) and no Composer.

## Out of scope
- Connecting to, monitoring or controlling real miners or pools; no network calls to miner IP addresses or pool URLs.
- Editing a miner's name, IP address or worker name, and deleting miners.
- Removing a profile picture without replacing it.
- Account deletion and personal-data export.
- Making 2FA mandatory for every user (it is opt-in per user).
- Admin users, roles, teams and shared miners; viewing other users' audit entries.
- Real email delivery. The app sends no email: password reset and email verification are not provided (10.8).
- Production deployment, HTTPS termination and public hosting.

## Open questions
None. Decisions made in drafting, which the user can change before approval:
- [x] 2FA is implemented, not only described in the README, and is opt-in per user.
- [x] Another user's miner returns 404, not 403, so its existence is not revealed.
- [x] Rate limit: 5 pool change requests per user per minute; sign-in and 2FA challenge: 5 attempts per minute.
- [x] Password policy: at least 12 characters.
- [x] The owner can see each miner's pool change history (6.6).
- [x] Images: JPEG, PNG or WebP, up to 2 MB and 4000 × 4000 pixels, always re-encoded.

## Change log
- 2026-12-07: requirements approved (1.1–9.4, NFR-1–NFR-9).
- 2026-12-07 (design phase): the user re-approved four groups of changes found by the threat model and test strategy:
  - **A, fixes and clarifications:** 10.1, 10.2, 10.3, 10.7, 10.8 and 10.10; amendments to 2.11, 4.8, 7.4, 8.4 and NFR-7; product.md personal-data list.
  - **B, hardening already designed:** NFR-10 and NFR-12.
  - **C, abuse limits and auth logging:** 10.4, 10.5, 10.6 and NFR-11.
  - **D, stronger passwords:** 10.9 and the Argon2id amendment to NFR-1. This includes approval to download the SecLists common-password list (MIT) into the repository.
- 2026-12-08 (verification, after gates 2 and 3): the user approved 2.13 (the TOTP secret is never retrievable once 2FA is on), 10.11 (rate limit and logging on password confirmation) and an addition to NFR-12 (no compiler toolchain or Composer in the runtime image).
- 2026-12-08 (implementation, after task 3): the user decided that uploads are rejected (1) when the file name has a PHP-executable extension, even if the content is a real image, and (2) when the bytes contain PHP code, even if the file is a valid image named `.jpg`. Added 7.11 and 7.12; 7.2 clarified; 8.3 now proves the rejection and also the neutralisation of payloads a byte scan cannot see.
