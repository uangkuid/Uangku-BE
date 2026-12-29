# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Uangku-BE is a Laravel 13 REST API backend for a personal finance management app. It manages users, family groups, wallets, and transactions with end-to-end encryption support. The server runs via Laravel Octane with FrankenPHP.

## Commands

```bash
# Run all tests
php artisan test
./run-tests.sh

# Run a specific test suite
php artisan test --testsuite=Unit
php artisan test --testsuite=Feature

# Run a specific test file or method
php artisan test tests/Unit/Helpers/EncryptionHelperTest.php
php artisan test --filter test_encrypt_returns_array_with_iv_and_data

# Code style (Laravel Pint)
./vendor/bin/pint

# Start dev server locally (Octane)
php artisan octane:start

# Database migrations & seeding
php artisan migrate
php artisan db:seed

# Regenerate Filament Shield permissions for the admin panel (also run by DatabaseSeeder)
php artisan shield:generate --all --panel=staffsus --option=permissions

# Start via Docker (desktop dev, mac/Ubuntu — builds locally, named volumes)
docker compose -f docker-compose-desktop.yaml up --build

# Start via Docker (dev server — image :dev, hardcoded /home/oratakashi paths)
docker compose -f docker-compose-dev.yaml up -d

# Start via Docker (production server — image :latest)
docker compose up -d
```

## Architecture

### Layer Pattern
Controllers → Services → Repositories → Models. Uses `yaza/laravel-repository-service` (formerly `laravel-easy-repository`). Each domain (Auth, User, Wallet, etc.) has an interface + `Implement` class pair for both Service and Repository. Not every repository has a matching service — some (e.g. `Redis`, `S3`, `UserKey`, `FamilyKey`, `WalletAccess`, `WalletSnapshot`) are consumed directly by other domains' services.

```
app/
├── Http/Controllers/Api/   # Thin controllers — validate input, call service, return BaseResponse
├── Services/               # Business logic (interface + Implement per domain)
├── Repositories/           # DB queries (interface + Implement per domain)
├── Models/                 # Eloquent models, all extend BaseModel
├── Http/Resources/         # BaseResponse wraps all API responses
├── Http/Middleware/        # Route guards: token.access, web.origin, family, wallet, wallet-admin, family-admin, session, transaction
├── Helpers/                # EncryptionHelper, TokenHelper (static utility classes)
├── Enums/                  # RoleWallet, RoleFamily, FamilyMemberStatus, UserStatus, WalletStatus, WalletType, OtpType, RedisKey
├── Exceptions/              # AuthException, EncryptionException, FamilyException, GeneralException, PinException, SecurityException, SessionException, UserException
├── Filament/               # Admin panel resources (Filament v5, panel id "staffsus")
└── Policies/, Observers/   # Model-level authorization and lifecycle hooks
```

### API Response Shape
All responses go through `BaseResponse` which returns:
```json
{ "status": 200, "message": "...", "data": {...} }
```
Response-level encryption (the old `IS_NEED_ENCRYPT` flag) was removed entirely — see `BaseResponse.php`. Financial data is encrypted client-side under the Zero-Knowledge architecture instead (see `docs/encryption.md`).

### Authentication
JWT via `php-open-source-saver/jwt-auth` (HS256). Login/register return an access token (`jwt.ttl`, 60 min) and a refresh token (`jwt.refresh_token_ttl_days`, 7 days; unrelated to the library's `jwt.refresh_ttl`). Auth-adjacent flows (pre-register OTP, forgot/reset password, PIN setup) live under `routes/api.php`'s `auth`/`otp`/`pin` prefixes.

- **Token type (`typ` claim)** — both tokens are signed with the same secret and told apart only by `typ`: `access` (default, from `User::getJWTCustomClaims()`) or `refresh` (`TokenHelper::generateRefreshToken()`). Tokens without `typ` are rejected.
- **Protected routes** — always use `['auth:api', 'token.access']` together. `auth:api` alone accepts a refresh token; `JwtHardeningTest` fails if a route lacks `token.access`.
- **Token source** — `Authorization: Bearer` only (parser chain set in `AppServiceProvider`). Query string, body, route params and cookies are ignored. `logout`/`refresh-token` take `refresh_token` from the request body (mobile) or from the refresh cookie (web, see below). **Never add the `Cookies` parser to the chain.**
- **Refresh** — `POST /api/auth/refresh-token` is deliberately outside `auth:api` (throttled), the Bearer token is optional. Tokens rotate on every use; a correctly signed refresh token with no session revokes **all** sessions of that user (a signed-out session is not "no session": it answers a plain 401). Exception, for a client that missed the answer: within `jwt.refresh_token_grace_seconds` (60) of the rotation, and only while the session that replaced it was never used, the old token works again; that session is then deleted, so one live session remains and reuse is still detected (`user_seasons.previous_refresh_token_hash`, `rotated_at`). Because the guard is bypassed, `UserSessionService::rotateSession()` checks suspended/banned status itself.
- **Logout** — requires an access token; the refresh token's `sub` must match it (403 otherwise).
- **Sessions (devices)** — both tokens carry `sid` (`user_seasons.session_id`, kept across rotations). `token.access` rejects an access token without an active session, so logout and sign-outs take effect at once: issue tokens only through `UserSessionService::startSession()` (tests: `$this->signIn($user)`, or `actingWithToken()` for direct service calls). Logout and signing a device out set `revoked_at` (the row stays until its token can no longer be decoded, `jwt.leeway` included); a sign-out does so under the users row lock and deletes the device's `pin_unlocks`. Anything that binds state to a session after `token.access` must recheck it under that lock (see `PinServiceImplement::assertSessionActive()`); use `signOutSession`/`signOutOtherSessions`/`signOutAllSessions`, never delete rows by hand. API: `GET|DELETE /api/user/sessions`, `DELETE /api/user/sessions/{id}`. Web login continues the session of the browser's own cookie. Only `App\Helpers\DeviceLabel`'s name and type are stored, never the user agent or IP.
- **At rest** — `user_seasons.refresh_token_hash` holds SHA-256 of the refresh token. Pass plaintext to the repository (it hashes); never store or log it.
- `JWTAuth::claims()` is sticky on the instance: reset it (`JWTAuth::claims([])`) after issuing a token with inline claims.

#### Web mode (refresh token in an HttpOnly cookie)
Client contract: `docs/web-auth.md`. The SPA is same-origin with `/api`; mobile behaviour is the default and must not change.

- **Selection** — `X-Client-Type: web` on register, login, refresh-token and logout. It only picks the transport; never use it for authorization.
- **No mixing** — web: `refresh_token` never appears in a response body, is read from the cookie only, and a `refresh_token` in the body is a 400. Without the header the cookie is ignored. Never fall back from one source to the other.
- **Cookie** — read, set and expired only through `App\Helpers\WebAuthCookie`: `HttpOnly`, `SameSite=Strict`, `Path=/`, no `Domain`, `Secure` and name from `config/auth_web.php` (validated at boot; `__Host-` requires Secure). Attach it to the response (`withCookie`), not `Cookie::queue`. **Never add `EncryptCookies` to the `api` group**: the cookie is not encrypted and would silently read as null.
- **CSRF** — every route that reads the cookie needs the `web.origin` middleware (allowlisted `Origin`, else 403 with session and cookie untouched), on top of `SameSite=Strict` and the custom header. Do not enable CORS `supports_credentials`: Laravel's default CORS config allows any origin *without* credentials, and the header layer depends on that.
- **Responses** — `SecureAuthResponses` (prepended to the `api` group) sets `Cache-Control: no-store` on all of `/api/auth/*` and clears the cookie when a web refresh gets 401/403.
- Cookie headers hold plaintext refresh tokens: never log them (masked in `config/debugbar.php`).

### Encryption System
Zero-Knowledge: the server never encrypts or decrypts financial data. Contract: `docs/encryption.md`.

- **Envelope v3** (§4.3): every financial field (wallet name/amount, transaction amount/note, snapshot balance, family name) and every family key wrap is `{"v":3,"kid","ek","ct","sig"}`, sealed and signed by the client. The server only checks the shape (`App\Rules\EnvelopeV3`, `kid` must be the authenticated user) and stores it. Never verify, rewrite or re-encrypt envelopes server-side.
- **Rebrand (Uangku → Orata)**: new Secret Keys start with `ORATA-`, existing ones keep `UANGKU-` and are never rewritten (the prefix is HKDF input). The `uangku-*` crypto labels, the cookie name and the `uangku:*` commands keep the old name on purpose; renaming a label locks stored data.
- **Client ids + revision**: wallets, transactions and families are created with a client-generated UUID (it is part of the signed context). Updates must send `revision` = stored + 1; repositories update conditionally on the previous revision and throw `RevisionConflictException`, which controllers map to **409** with `data.revision` (`data.key_version` for family key rotation). Never bump a revision without the client's new envelope. Snapshots are numbered per wallet (`wallet_snapshots.revision`, unique with `wallet`).
- `EncryptionHelper::envelopeAad()` is the only PHP implementation of the context string; seeders, tests and `php artisan uangku:kdf-vectors` (Set F) call it. Signing keys are ECDSA P-256 (`user_keys.sign_public_key` / `wrapped_sign_private_key`).
- OTP sessions burn after 5 wrong guesses (`App\Helpers\OtpAttempts`). Changing or resetting credentials revokes every session and, through `users.token_version` (JWT claim `tv`, checked by `token.access`), every outstanding access token (refresh tokens carry `tv` too: `rotateSession()` rejects an older one and `UserSessionService::create()` refuses to store it); a reset also deletes the user's `family_member_keys`.
- **PIN unlock** (§11.1): `pin_unlocks.secret` is the server's half of a device key, handed out only for a correct PIN. Every PIN check goes through `PinServiceImplement::attemptPin()` (5 wrong per account, then blocked until a password login); never compare a PIN anywhere else. Anything that changes the PIN or the credentials must delete the user's `pin_unlocks`.
- **Passkeys** (§11.2): `App\Helpers\WebAuthn` is the only code that calls the WebAuthn library. Adding one takes the password and an e-mailed code, removing one the code. The PRF result must never reach the server or a log. A password reset deletes the user's `passkeys`; a password change keeps them.
- The one server-readable exception is email (`MAIN_SYSTEM_KEY`, AES-256-GCM) plus its blind index. `MAIN_*` keys are read through `config('uangku.*')`, never `env()`.

### Models
All models extend `BaseModel` which serializes dates to ISO 8601 in Asia/Jakarta timezone. All primary keys are UUIDs (`HasUuids` trait). Many models use `SoftDeletes`. Foreign keys store IDs as column names matching the related table (e.g., `wallets`, `families`, `users` column names).

### Infrastructure (Docker Compose)
- **MariaDB** — primary database
- **Redis** — caching and session (via Predis)
- **MinIO** — S3-compatible object storage for avatars (via `league/flysystem-aws-s3-v3`)

### Admin Panel
Filament v5 admin panel, panel id `staffsus`, served at `/staffsus` (`app/Providers/Filament/StaffsusPanelProvider.php`). Resources: Users, Categories, Wallets, Transactions, Families, FeatureStatuses, SystemConfigs, StaffAccounts, AuditLogs.

- Admin auth model is `StaffAccount` (guard `web`), authorized via `spatie/laravel-permission` + `bezhansalleh/filament-shield` roles/permissions — **not** a legacy `role` column (that column was decommissioned; `HasRoles` on `StaffAccount` is the source of truth now).
- `database/seeders/DatabaseSeeder.php` runs `shield:generate` before seeding so permission rows always exist on a fresh DB, then seeds roles via `ShieldRoleSeeder` and staff accounts via `StaffAccountSeeder`.
- Panel UI is localized (English/Indonesian) via `lang/{en,id}/staffsus/*.php` translation files (one file per resource domain, e.g. `wallets.php`, `transactions.php`, `enums.php`, `navigation.php`).

## Testing Notes

Tests use a real database (not SQLite in-memory — the `<!-- <env name="DB_DATABASE" value=":memory:"/> -->` lines in `phpunit.xml` are commented out). Configure `.env.testing` with a real test DB connection. Feature tests use `RefreshDatabase`. The `run-tests.sh` script handles environment setup automatically.

## Key Environment Variables

| Variable | Purpose |
|---|---|
| `MAIN_SALT_KEY` | Pepper for `bcrypt(authKey)` and `bcrypt(PIN)` (must be >= 32 chars, see `docs/encryption.md` §4) |
| `MAIN_SYSTEM_KEY` | Server key for the one deliberate ZK exception: email (AES-256-GCM) |
| `MAIN_BLIND_INDEX_KEY` | HMAC key for the email blind index (lookup without decrypting) |
| `JWT_SECRET` | JWT signing secret |
| `JWT_REFRESH_TOKEN_GRACE_SECONDS` | How long a rotated refresh token still works for a client that missed the answer (default 60, 0 = off) |
| `AUTH_WEB_COOKIE_NAME` | Web refresh cookie name (default `__Host-uangku_rt`) |
| `AUTH_WEB_COOKIE_SECURE` | `Secure` flag of that cookie (default `true`) |
| `AUTH_WEB_ALLOWED_ORIGINS` | CSV of web client origins allowed to refresh/logout (default empty = none) |
| `PASSKEY_RP_ID` | Domain passkeys are bound to (default `orata.id`); changing it breaks them all |
| `PASSKEY_ALLOWED_ORIGINS` | CSV of origins that may use passkeys (default empty = passkeys off) |

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== laravel-octane/core rules ===

# Laravel Octane

This application uses Laravel Octane, a long-running PHP server. The application bootstraps once and handles many requests within the same process.

- Never store request-specific state in singletons or static properties, because it can leak across requests.
- Use `config('octane.server')` to detect the active driver (`swoole`, `roadrunner`, or `frankenphp`).
- Prefer scoped bindings (`$this->app->scoped()`) over singletons for per-request services.

When working on Octane-specific features (concurrency, shared tables, memory, driver configuration, testing), invoke `octane-development` for detailed rules.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
