# Product

## Purpose
A small web application where a signed-in user keeps a list of their own cryptocurrency mining machines ("miners") and points each one at a mining pool. It exists as a take-home build exercise: the code is delivered as a public GitHub repository and is judged on correct, secure handling of authentication (including TOTP two-factor), ownership checks, input validation, rate limiting, an audit trail for pool changes, and safe file uploads, proven by automated feature tests.

## Users and their jobs
- Miner owner (registered user): register and sign in, optionally protect the account with TOTP 2FA, add miners (name, IP address, pool URL, worker name), change the pool URL of their own miners, upload a profile picture.
- Reviewer (grader): clone the public repository, start the app and run the tests from the README on a clean machine with Docker only, and read the code to see how each security requirement is met.

## Key constraints
- Laravel 11 or newer (from the brief).
- Delivered as a public GitHub repository: no secrets, `.env` files, keys or real personal data may ever be committed.
- Personal data handled: name, email, password hash, 2FA secret and recovery codes, profile picture, miner IP addresses, worker names (may contain a wallet address), IP addresses in the audit log and in security log entries, and rate-limiter keys (email and IP, kept about one minute). Keep it to that minimum.
- Accessibility target: WCAG 2.2 AA.
- Language: English UI, left-to-right.
- The reviewer's machine needs Docker only (no local PHP or Composer).

## Out of scope
- Connecting to, monitoring or controlling real miners or pools (no network calls to miner IPs or pool URLs).
- Teams, roles, admin panels, sharing miners between users.
- Payments, production hosting, real email delivery.
- Parts of the exercise other than Part 1 (they are written questions, not code).
