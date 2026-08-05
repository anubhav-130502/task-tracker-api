# Installation Guide (Backend)

Local development setup for this API, from a clean machine to a working `/health` check. This
API is one half of a two-repo project — the Angular frontend lives in a companion `task-tracker`
repository with its own installation guide; nothing below requires it, but the app is only useful
end-to-end once both are running.

## Prerequisites

| Tool | Version | Notes |
| --- | --- | --- |
| PHP | 8.2+ | Extensions: `pdo`, `pdo_mysql`, `json`, `mbstring`, `zip` (attachment MIME sniffing uses `ZipArchive`), `fileinfo` |
| Composer | 2.x | |
| MySQL | 8.0+ | MariaDB (as bundled with XAMPP) also works — see the port note below |

If you're using XAMPP: enable the `mysqli`, `pdo_mysql`, `mbstring`, `zip`, and `fileinfo`
extensions in `php.ini` if they aren't already, and restart Apache/MySQL.

## 1. Install dependencies

```bash
composer install
```

## 2. Configure environment

```bash
cp .env.example .env          # Windows: copy .env.example .env
```

Generate a real JWT secret — the app refuses to boot with the placeholder value:

```bash
php -r "echo bin2hex(random_bytes(32));"
```

Paste the output into `JWT_SECRET` in `.env`. At minimum also check `DB_HOST`/`DB_PORT` match
your MySQL install (see the port note in [ENVIRONMENT.md](ENVIRONMENT.md#database-pdo)) and
`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD`. If the frontend runs somewhere other than
`http://localhost:4200`, update `CORS_ALLOWED_ORIGINS` too.

## 3. Create the database and run migrations

```bash
php bin/migrate.php create-database   # CREATE DATABASE IF NOT EXISTS
php bin/migrate.php migrate           # apply all 21 migrations
php bin/migrate.php seed              # reference data (roles, priorities, status templates)
```

Seeding is split into required reference data and an optional demo workspace:

```bash
php bin/migrate.php seed --file=004_demo_workspace   # sample users/project/board/tasks — skip in production
```

The demo accounts (`admin@tasktracker.test`, `manager@tasktracker.test`,
`employee@tasktracker.test`) all share the password `Password123!`.

### Alternative: import through phpMyAdmin

If you'd rather import a single SQL file than run the CLI migrator:

```bash
php bin/build-install-sql.php              # -> database/install.sql (schema + seeds + demo)
php bin/build-install-sql.php --no-demo    # schema + reference data only, no demo workspace
```

Then in phpMyAdmin: **Import → Choose File → `database/install.sql` → Go**. It creates the
database itself, records all migrations as applied, and is regenerated from the real migration
files — never hand-edit it.

## 4. Start the server

```bash
composer start     # http://localhost:8080, via `php -S localhost:8080 -t public`
```

Verify it's up:

```bash
curl http://localhost:8080/
curl http://localhost:8080/api/v1/ping
curl http://localhost:8080/health         # 503 here means the database isn't reachable
```

## 5. Run the test suite

```bash
vendor/bin/phpunit
```

## Sanity checklist

- [ ] `curl http://localhost:8080/health` returns `200`
- [ ] `POST /api/v1/auth/login` with a demo account returns a token pair
- [ ] Creating a project via the API (or from the frontend, once it's pointed at this server)
      succeeds end-to-end
- [ ] An email-triggering action (e.g. assigning a task) writes a rendered HTML file under
      `storage/logs/mail/` (confirms `MAIL_MAILER=log` is working without needing real SMTP)

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| `RuntimeException` on any request mentioning `JWT_SECRET` | `.env` still has the placeholder secret — generate a real one (step 2). |
| `/health` returns `503` | Wrong `DB_HOST`/`DB_PORT`, or MySQL isn't running. XAMPP's phpMyAdmin defaults to port 3306 (MariaDB) — a standalone MySQL install is often 3307; make sure `.env` points at the server you actually migrated. |
| Frontend gets a CORS error in the browser console | Wrong `CORS_ALLOWED_ORIGINS` for the frontend's actual origin, or this server isn't running. |
| Login always returns `429` | You've tripped the login rate limiter during testing (default 5 attempts/account or 20/IP per 15 minutes) — see [ENVIRONMENT.md](ENVIRONMENT.md), or clear the `rate_limits` table. |
| File upload rejected with an unexpected type error | The server sniffs real file content via `fileinfo`, not the extension or the client's claimed MIME type — confirm the `fileinfo` PHP extension is enabled. |
