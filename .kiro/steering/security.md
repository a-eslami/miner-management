# Security scope

Status: CONFIRMED by the user on 2026-12-08 (task 24).

## Authorized targets
- The local working copy at `d:\Projects\Mining` and the images built from it (`miner-management-app:local`, `miner-management-web:local`, `miner-management-test:local`).
- This project's own Docker stack, started for testing in task 22, at `http://127.0.0.1:<APP_PORT>` (8000, or 8001 when 8000 is busy).
  - Before any request, confirm with `docker compose ps` that the port belongs to this project's `web` container.
  - Port 8000 on this machine is sometimes held by an unrelated local service. That service is never a target.

## Allowed test types
- **Static checks:**
  - secrets scan;
  - SAST;
  - dependency audits (Composer, npm);
  - Dockerfile, compose and GitHub Actions checks;
  - container image scan.
- **Dynamic checks, against the local stack above only:**
  - security headers;
  - CSRF;
  - authenticated checks with test accounts;
  - authorization (IDOR) checks between two test users;
  - upload abuse using the project's own generated fixtures;
  - rate-limit checks, at no more than twice each configured limit.

## Not allowed
- Any target other than those above: no production, staging or public host, and no third-party service.
- Load or denial-of-service testing.
- Brute force beyond rate-limit verification.
- Social engineering.
- Testing any other local service or container on this machine.
- Changing or deleting data in the `miner-management_app-data` volume, except records created by the test itself.

## Test accounts and data
- Accounts are created during the test with `@example.com` emails and random passwords that are never written to reports or logs.
- Miner data uses documentation IP ranges (192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24, 2001:db8::/32) and `example.com` pool hosts.
- No real personal data.

## Contacts and stop conditions
- **Contact:** the project owner (the user), through the spec-driven lead.
- **Stop and report immediately on any of these:**
  - a request reaching a non-local host;
  - unexpected loss or change of existing data;
  - the host machine becoming unresponsive;
  - a discovered secret or key;
  - any behaviour suggesting code execution from an upload.
