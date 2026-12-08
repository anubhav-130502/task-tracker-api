# Task Tracker API

REST API for the Task Tracker Angular client, built on **Slim Framework 4** and **PHP 8.2**.

Project and task management: projects, Kanban boards, tasks with labels/priorities/attachments,
threaded comments with @mentions, activity logging, in-app + email notifications, a personal
dashboard, global search, exportable reports, and role-based administration (roles, permissions,
priorities, board status templates, SMTP/application settings).

> This repo also has [`INSTALLATION.md`](INSTALLATION.md), [`DEPLOYMENT.md`](DEPLOYMENT.md),
> [`API_DOCUMENTATION.md`](API_DOCUMENTATION.md) (every endpoint), [`ENVIRONMENT.md`](ENVIRONMENT.md)
> (every variable), and [`PRODUCTION_READINESS.md`](PRODUCTION_READINESS.md). This README is the
> overview; those cover their topic in full. The companion Angular frontend is a separate
> `task-tracker` repository with its own copies of the same document set, scoped to the frontend.

---

## Requirements

| Requirement | Version |
| ----------- | ------- |
| PHP         | 8.2+ (`pdo`, `pdo_mysql`, `json`, `mbstring`, `zip`, `fileinfo`) |
| Composer    | 2.x |
| MySQL       | 8.0+, or MariaDB 10.4+ (XAMPP). Other databases are not supported. |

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

See [`INSTALLATION.md`](INSTALLATION.md) for database setup, seeding, and the full
troubleshooting table.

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

21 migrations build the schema (InnoDB, `utf8mb4_unicode_ci`), one table per file, each with an
`@UP`/`@DOWN` section, so a failure has a blast radius of one object (MySQL cannot roll back DDL
inside a transaction).

### Importing through phpMyAdmin

For a GUI import, generate a single self-contained file:

```bash
php bin/build-install-sql.php              # -> database/install.sql (schema + seeds + demo)
php bin/build-install-sql.php --no-demo    # schema + reference data only
```

Then in phpMyAdmin: **Import → Choose File → `database/install.sql` → Go**. The file creates the
database itself, so no database needs to be selected first, and records every migration as
applied so `php bin/migrate.php migrate` correctly reports "nothing to migrate" afterwards.

`install.sql` is **generated** from the migrations, so it cannot drift — rebuild it after changing
any migration or seed.

> XAMPP's phpMyAdmin connects to **MariaDB on port 3306**, which is a different server from a
> standalone MySQL install (commonly port 3307). Point `.env` at whichever one you actually use.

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

## Response contract & endpoints

Every response (success, validation failure, 404, or unhandled crash) is the same four-key
envelope. Full contract, status codes, and the complete endpoint list (auth, users, projects,
boards, tasks, attachments, comments, notifications, dashboard, search, reports, roles,
priorities, status templates, settings) are documented in
[`API_DOCUMENTATION.md`](API_DOCUMENTATION.md) rather than duplicated here.

## Architecture

Requests flow strictly in one direction. Each layer only knows about the one beneath it:

```
HTTP → Middleware → Controller → Service → Repository → PDO
                        ↑           ↓
                    Validator     Model
```

| Layer | Directory | Responsibility | Must not |
| ----- | --------- | --------------- | -------- |
| Controllers  | `src/Controllers`  | Parse the request, delegate, shape the response | Contain SQL or business rules |
| Services     | `src/Services`     | Business rules, authorization (via Policy classes), transactions | Touch PSR-7 request/response |
| Repositories | `src/Repositories` | All database access, prepared statements | Contain business rules |
| Models       | `src/Models`       | Typed data carriers, row ↔ object mapping | Query the database |
| Validators   | `src/Validators`   | Input rules, `422` errors | Hit the database |
| Middleware   | `src/Middleware`   | Cross-cutting request concerns (auth, roles, CORS, request id) | Hold state between requests |
| Helpers      | `src/Helpers`      | Stateless utilities (`ApiResponse`, `Env`, `Paginator`) | Depend on other layers |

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
else in the codebase reads `$_ENV` or `getenv()` directly — use `env()` or `App\Helpers\Env`. Every
variable is documented in [`ENVIRONMENT.md`](ENVIRONMENT.md).

> `APP_DEBUG=true` must never be set in production; `config/settings.php` additionally forces
> error details off whenever `APP_ENV=production`.

## Authentication & authorization

Two tokens, different jobs:

- **Access token** — short-lived (1h default) stateless JWT, never stored server-side. Sent as
  `Authorization: Bearer <token>`.
- **Refresh token** — long-lived (14d default) JWT whose `jti` is recorded in `refresh_tokens`
  alongside a SHA-256 hash of the token. Stateless verification *plus* the ability to revoke.

Every refresh **rotates**: the presented token is revoked and the replacement records `parent_id`
pointing at it. Presenting an already-rotated token means it leaked, so the API revokes **every**
session for that user and forces a fresh login.

`AuthMiddleware` verifies the JWT **and reloads the user on every request**, so a suspension takes
effect immediately rather than waiting out the token's expiry. `RoleMiddleware` authorizes by role
slug or minimum privilege level:

```php
$group->get('/reports', [ReportController::class, 'index'])
    ->add(RoleMiddleware::allow('admin', 'manager'))  // runs second
    ->add(AuthMiddleware::class);                     // runs first

// or by privilege level, so a new role above Manager is covered automatically
->add(RoleMiddleware::atLeast(50));
```

Per-resource authorization (does this specific caller own/belong to this project/board/task?) is
handled by a Policy class per resource (`ProjectPolicy`, `TaskPolicy`, `BoardPolicy`,
`CommentPolicy`, `UserPolicy`), called from the Service layer.

### Password handling

bcrypt via `password_hash` (`BCRYPT_COST`, default 12), rehashed automatically on login when the
cost changes. Reset and refresh tokens are stored **only** as SHA-256 hashes.

- **No user enumeration.** Wrong password and unknown email return the identical 401 message, and
  login runs a dummy bcrypt verify when the account is missing so both paths take the same time.
  `forgot-password` always returns 200 regardless of whether the address exists.
- **Any password change ends every session**, because that is how a user responds to a suspected
  compromise. `change-password` returns a fresh token pair so the caller stays signed in.
- **Reset tokens are single-use** and requesting a new link invalidates the previous one.

### Rate limiting

Login and forgot-password are throttled by a DB-backed fixed-window counter
(`RateLimiterService`/`rate_limits` table) — per-account and per-IP on login, per-IP on
forgot-password. Limits and window are configurable via `.env` (see
[`ENVIRONMENT.md`](ENVIRONMENT.md#security)).

> **No mailer is wired up by default.** With `EXPOSE_RESET_TOKEN=true` (forced off when
> `APP_ENV=production`) `forgot-password` returns the token in its response so the flow is usable
> without SMTP configured. Set `MAIL_MAILER=smtp` with real credentials to actually send.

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
(`LoginRequestValidator`, `CreateTaskRequestValidator`, …), which keeps the contract for an
endpoint in one place and unit-testable without HTTP:

```php
$data = $this->loginValidator->validate($this->body($request));
```

## Adding a feature

1. `src/Models/Thing.php` — extend `AbstractModel`.
2. `src/Repositories/ThingRepository.php` — extend `AbstractRepository`.
3. `src/Services/ThingService.php` — extend `AbstractService`.
4. `src/Controllers/ThingController.php` — extend `AbstractController`.
5. Register routes inside the `/api/v1` group in [`config/routes.php`](config/routes.php).
6. Add a migration in `database/migrations/`.

No container wiring is needed for autowired classes — only add an entry to
`config/dependencies.php` if a constructor needs a config value or interface binding.

## Deployment

See [`DEPLOYMENT.md`](DEPLOYMENT.md) for the full guide (document root, reverse proxy,
container compilation, log rotation, post-deploy checklist). The short version: the web server's
document root **must** be `public/`; everything else must stay unreachable over HTTP; set
`APP_ENV=production` and `APP_DEBUG=false`; `storage/logs` and `storage/cache` must be writable.
