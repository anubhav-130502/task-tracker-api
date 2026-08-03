# Task Tracker API

REST API for the Task Tracker Angular client, built on **Slim Framework 4** and **PHP 8.2**.

This repository currently contains the **project foundation only** — no authentication and no
business features. Everything below is the scaffolding those features will be built on.

---

## Requirements

| Requirement | Version |
| ----------- | ------- |
| PHP         | 8.2+ (`pdo`, `pdo_mysql`, `json`, `mbstring`) |
| Composer    | 2.x |
| MySQL       | 8.0+ (or PostgreSQL / SQLite — see `DB_DRIVER`) |

## Getting started

```bash
composer install
cp .env.example .env          # Windows: copy .env.example .env
php -r "echo bin2hex(random_bytes(32));"   # paste the result into JWT_SECRET
composer start                # serves http://localhost:8080
```

Verify:

```bash
curl http://localhost:8080/
curl http://localhost:8080/api/v1/ping
curl http://localhost:8080/health
```

Run the test suite:

```bash
vendor/bin/phpunit
```

## Database

Full design rationale — ER diagram, normalisation, cascade matrix, indexing strategy — is in
[`database/SCHEMA.md`](database/SCHEMA.md).

```bash
php bin/migrate.php create-database   # CREATE DATABASE IF NOT EXISTS, using .env
php bin/migrate.php migrate           # apply pending migrations
php bin/migrate.php seed              # reference data + demo workspace
php bin/migrate.php status            # what is applied / pending
php bin/migrate.php rollback --step=1 # revert the last batch
php bin/migrate.php refresh           # drop everything, migrate, seed
```

17 migrations build 17 tables (InnoDB, `utf8mb4_unicode_ci`) with 36 foreign keys, 94 indexes and
soft deletes on 8 tables. Migration files are the source of truth; each carries an `@UP` and an
`@DOWN` section and creates exactly one table, so a failure has a blast radius of one object
(MySQL cannot roll back DDL inside a transaction).

### Importing through phpMyAdmin

For a GUI import, generate a single self-contained file:

```bash
php bin/build-install-sql.php              # -> database/install.sql (schema + seeds + demo)
php bin/build-install-sql.php --no-demo    # schema + reference data only
```

Then in phpMyAdmin: **Import → Choose File → `database/install.sql` → Go**. The file creates the
database itself, so no database needs to be selected first.

`install.sql` is **generated** from the migrations, so it cannot drift — rebuild it after changing
any migration or seed. It also records all 17 migrations in the `migrations` table, so
`php bin/migrate.php migrate` correctly reports "nothing to migrate" against an imported database
instead of trying to rebuild it.

> XAMPP's phpMyAdmin connects to **MariaDB on port 3306**, which is a different server from a
> standalone MySQL install (commonly port 3307). Point `.env` at whichever one you actually use —
> the schema is verified on both.

### Seed data

| File | Contents | Required |
| --- | --- | --- |
| `001_roles.sql` | Admin, Manager, Employee | yes |
| `002_priorities.sql` | Lowest, Low, Medium, High, Highest | yes |
| `003_board_status_templates.sql` | Backlog, Todo, In Progress, Review, Testing, Done | yes |
| `004_demo_workspace.sql` | Sample users, project, board, tasks, comments | no — skip in production |

All seeds are idempotent: re-running them changes no row counts. The demo accounts
(`admin@`, `manager@`, `employee@tasktracker.test`) share the password `Password123!` and exist
only for local development.

### Two behaviours worth knowing

**Soft delete and unique keys.** Tables whose business key must survive a soft delete carry a
generated `active_flag` column (`1` while live, `NULL` once deleted) that participates in the
unique index. This allows re-registering a deleted user's email while still permitting only one
live account per address. `tasks` deliberately omits it — task numbers are never reused.

**Purging a project needs an order.** `DELETE FROM projects WHERE id = ?` fails on its own
(error 1451): the delete cascades to `tasks` and to `boards → board_statuses` simultaneously, and
`tasks.board_status_id` is `RESTRICT`. Delete the tasks first — see
[`database/maintenance/purge_project.sql`](database/maintenance/purge_project.sql). Normal
application flow soft-deletes projects, so this is a rare admin path.

## Response contract

**Every** response — success, validation failure, 404, or unhandled crash — is the same envelope
with exactly four keys:

```json
{
  "success": true,
  "message": "",
  "data": {},
  "errors": []
}
```

- `data` is an object (`{}` when empty) or an array for collections.
- `errors` is a flat list of `{ "field": "...", "message": "..." }` entries.
- When `APP_DEBUG=true` **and** `APP_ENV` is not `production`, exception details are attached
  under `data.debug` so the envelope shape never varies between environments.

Status codes in use: `200`, `201`, `400` (malformed JSON), `401`, `403`, `404`, `405`, `422`
(validation), `500`, `503` (dependency down).

## Endpoints

| Method | Path             | Auth | Purpose |
| ------ | ---------------- | ---- | ------- |
| GET  | `/`                             | –      | Discovery document |
| GET  | `/health`                       | –      | Readiness probe — `503` when the database is unreachable |
| GET  | `/api/v1/ping`                  | –      | Liveness probe, no dependency checks |
| POST | `/api/v1/auth/login`            | –      | Exchange credentials for a token pair |
| POST | `/api/v1/auth/refresh`          | –      | Rotate a refresh token |
| POST | `/api/v1/auth/forgot-password`  | –      | Request a reset link |
| POST | `/api/v1/auth/reset-password`   | –      | Redeem a reset token |
| GET  | `/api/v1/auth/me`               | Bearer | The authenticated user |
| POST | `/api/v1/auth/logout`           | Bearer | End one session, or all of them |
| POST | `/api/v1/auth/change-password`  | Bearer | Change password while signed in |

Status codes: `200` success · `401` bad credentials / invalid token · `403` suspended account or
insufficient role · `422` validation failure · `400` malformed JSON.

## Architecture

Requests flow strictly in one direction. Each layer only knows about the one beneath it:

```
HTTP → Middleware → Controller → Service → Repository → PDO
                        ↑           ↓
                    Validator     Model
```

| Layer | Directory | Responsibility | Must not |
| ----- | --------- | -------------- | -------- |
| Controllers  | `src/Controllers`  | Parse the request, delegate, shape the response | Contain SQL or business rules |
| Services     | `src/Services`     | Business rules, orchestration, transactions | Touch PSR-7 request/response |
| Repositories | `src/Repositories` | All database access, prepared statements | Contain business rules |
| Models       | `src/Models`       | Typed data carriers, row ↔ object mapping | Query the database |
| Validators   | `src/Validators`   | Input rules, `422` errors | Hit the database |
| Middleware   | `src/Middleware`   | Cross-cutting request concerns | Hold state between requests |
| Helpers      | `src/Helpers`      | Stateless utilities (`ApiResponse`, `Env`) | Depend on other layers |

Supporting directories: `src/Exceptions` (typed API errors), `src/Handlers` (error and fatal-error
rendering), `src/Database` (lazy PDO factory).

### Middleware pipeline

Slim executes middleware LIFO — the last one added is outermost:

```
CORS → RequestId → ErrorHandling → Routing → JsonBodyParser → route handler
```

CORS sits **outside** the error handler deliberately: otherwise an exception would bypass it and
the browser would report a misleading CORS error instead of the real failure.

### Dependency injection

PHP-DI 7 with autowiring. Controllers, services and repositories need **no** registration — they
are resolved from their constructor type hints. Only things needing configuration are declared in
[`config/dependencies.php`](config/dependencies.php).

## Configuration

All settings come from the environment via [`config/settings.php`](config/settings.php). Nothing
else in the codebase reads `$_ENV` or `getenv()` directly — use `env()` or `App\Helpers\Env`.

See [`.env.example`](.env.example) for every available variable.

> `APP_DEBUG=true` must never be set in production; `config/settings.php` additionally forces
> error details off whenever `APP_ENV=production`.

## Authentication

Two tokens, different jobs:

- **Access token** — short-lived (1h) stateless JWT, never stored server-side. Sent as
  `Authorization: Bearer <token>`.
- **Refresh token** — long-lived (14d) JWT whose `jti` is recorded in `refresh_tokens` alongside a
  SHA-256 hash of the token. Stateless verification *plus* the ability to revoke.

```
POST /auth/login   →  { access_token, refresh_token, expires_in, token_type, user }
POST /auth/refresh →  same shape, with a NEW refresh token (the old one is revoked)
```

### Refresh-token rotation and reuse detection

Every refresh **rotates**: the presented token is revoked and the replacement records
`parent_id` pointing at it. Presenting an already-rotated token means it leaked, so the API
revokes **every** session for that user and forces a fresh login. That kills the attacker's stolen
token and the legitimate user's — the correct outcome, since there is no way to tell which is which.

### What the middleware does

`AuthMiddleware` verifies the JWT **and reloads the user on every request**. A signature stays
valid until expiry, so without the reload an account suspended a minute ago would keep working for
up to an hour. Suspended → `403`, deleted → `401`.

`RoleMiddleware` authorises. It takes no container dependencies, so it is constructed inline.
Because Slim runs middleware LIFO, add it **before** `AuthMiddleware` so it runs **after**:

```php
$group->get('/reports', [ReportController::class, 'index'])
    ->add(RoleMiddleware::allow('admin', 'manager'))  // runs second
    ->add(AuthMiddleware::class);                     // runs first

// or by privilege level, so a new role above Manager is covered automatically
->add(RoleMiddleware::atLeast(50));
```

It is deliberately attached to no route yet — nothing needs it until project management lands.

### Password handling

bcrypt via `password_hash` (`BCRYPT_COST`, default 12), rehashed automatically on login when the
cost changes. Reset and refresh tokens are stored **only** as SHA-256 hashes.

Three behaviours worth knowing:

- **No user enumeration.** Wrong password and unknown email return the identical 401 message, and
  login runs a dummy bcrypt verify when the account is missing so both paths take the same time.
  `forgot-password` always returns 200 regardless of whether the address exists.
- **Any password change ends every session**, because that is how a user responds to a suspected
  compromise. `change-password` returns a fresh token pair so the caller stays signed in.
- **Reset tokens are single-use** and requesting a new link invalidates the previous one.

> **No mailer is wired up yet.** With `EXPOSE_RESET_TOKEN=true` (forced off when
> `APP_ENV=production`) `forgot-password` returns the token in its response so the flow is usable
> locally. Replace this with an email send when a mailer is added.

### Not implemented

**Registration** — it was not among the requested features. Accounts currently come from the seed
or an admin. **Rate limiting** on login and forgot-password is the most important hardening still
missing; the throttle on password resets (`PASSWORD_RESET_THROTTLE`) is per-account only.

## Validation

```php
$data = $this->validate($request, [
    'title'    => 'required|string|min:3|max:255',
    'status'   => 'required|in:todo,doing,done',
    'due_date' => 'nullable|date',
    'priority' => 'nullable|integer|between:1,5',
]);
```

A failure throws `ValidationException`, rendered automatically as `422` with per-field errors.
`validate()` returns only the validated keys, so unexpected input is never forwarded.

Available rules: `required`, `nullable`, `string`, `integer`, `numeric`, `boolean`, `array`,
`email`, `url`, `uuid`, `date`, `min`, `max`, `between`, `in`, `not_in`, `regex`, `same`,
`different`, `confirmed`, `password`.

`password` enforces the shared policy — 8+ characters with an uppercase letter, a lowercase letter
and a digit — so reset and change use identical rules.

Endpoints with more than a trivial rule set get their own validator class in `src/Validators`
(`LoginRequestValidator`, `ResetPasswordRequestValidator`, …), which keeps the contract for an
endpoint in one place and unit-testable without HTTP:

```php
$data = $this->loginValidator->validate($this->body($request));
```

## Adding a feature

1. `src/Models/Task.php` — extend `AbstractModel`.
2. `src/Repositories/TaskRepository.php` — extend `AbstractRepository`.
3. `src/Services/TaskService.php` — extend `AbstractService`.
4. `src/Controllers/TaskController.php` — extend `AbstractController`.
5. Register routes inside the `/api/v1` group in [`config/routes.php`](config/routes.php).
6. Add a migration in `database/migrations/`.

No container wiring is needed — autowiring handles it.

## Deployment notes

- The document root **must** be `public/`. Everything else (source, `.env`, logs) must stay
  unreachable over HTTP.
- Set `APP_ENV=production` and `APP_DEBUG=false`. This also enables PHP-DI container compilation
  into `storage/cache`; clear that directory on deploy.
- `storage/logs` and `storage/cache` must be writable by the web server user.
