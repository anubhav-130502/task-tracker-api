# Deployment Guide (Backend)

This API is typically deployed behind the same origin as its Angular frontend (a separate repo),
with the web server reverse-proxying `/api/*` to PHP-FPM and serving the frontend's static build
for everything else. This document covers the backend's half of that; see the frontend repo's own
`DEPLOYMENT.md` for the other half.

```
                 ┌─────────────────────────┐
  Browser  ───▶  │  Web server (nginx/      │
                 │  Apache)                 │
                 │   /            → frontend static build (separate repo)
                 │   /api/*       → PHP-FPM │  public/index.php (this repo)
                 └─────────────────────────┘
                              │
                              ▼
                         MySQL 8
```

## 1. Ship the code

Exclude from the deploy artifact: `.env` (deploy environment variables separately — see
[ENVIRONMENT.md](ENVIRONMENT.md)), `storage/logs/*`, `storage/cache/*`, `tests/`, `.git/`. Do
**not** exclude `vendor/` unless your deploy pipeline runs the command below on the target.

```bash
composer install --no-dev --optimize-autoloader
```

## 2. Document root — the single most important thing to get right

**The web server's document root must point at `public/`, not the project root.** Everything
else (`src/`, `.env`, `storage/`, `composer.json`, `vendor/`) must be unreachable over HTTP.
`public/` contains only `index.php`, the front controller, plus `public/.htaccess` for
Apache/`mod_rewrite` hosts.

A root-level `.htaccess` safety net exists (forwards everything into `public/`) for setups that
can't point the document root correctly, but it's a fallback, not the recommended layout — prefer
fixing the vhost/document root.

Nginx example:

```nginx
server {
    listen 80;
    server_name api.example.com;
    root /var/www/task-tracker-api/public;
    index index.php;

    location / {
        try_files $uri /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
    }

    # Some hosts strip Authorization before PHP sees it — public/.htaccess
    # already handles this for Apache; for nginx, ensure your fastcgi_param
    # HTTP_AUTHORIZATION is forwarded (it is by default with fastcgi_params
    # on most distros, but confirm with your PHP-FPM pool config).
}
```

## 3. Environment

Set real environment variables (not a committed `.env`) for at minimum:
`APP_ENV=production`, `APP_DEBUG=false`, `JWT_SECRET` (unique, 64+ random chars),
`DB_*`, `MAIL_*`, `FRONTEND_URL` (the real frontend origin), `CORS_ALLOWED_ORIGINS` (the real
frontend origin — no wildcard). Full reference: [ENVIRONMENT.md](ENVIRONMENT.md).

`EXPOSE_RESET_TOKEN` is force-disabled by the app whenever `APP_ENV=production`, but set it
`false` explicitly anyway — don't rely on the safety net.

## 4. Database

```bash
php bin/migrate.php create-database   # if it doesn't already exist
php bin/migrate.php migrate
php bin/migrate.php seed              # reference data only — do NOT seed the demo workspace in production
```

`php bin/migrate.php status` shows what's applied before you run anything against a production
database. Migrations are one-table-per-file and MySQL can't roll back DDL in a transaction, so a
failed migration has a blast radius of one table — check `status` and fix forward rather than
assuming a clean rollback.

## 5. Container compilation & writable directories

Setting `APP_ENV=production` makes `config/bootstrap.php` compile the PHP-DI container into
`storage/cache/` — a real perf win, but it means:

- `storage/cache/` **must be cleared on every deploy** that changes `config/dependencies.php` (a
  stale compiled container silently ignores new definitions).
- `storage/cache/`, `storage/logs/`, and `storage/uploads/` must be writable by the web server
  user (`www-data`, `nginx`, etc.).

## 6. Logging

`storage/logs/app.log` is a single flat file (`StreamHandler`, no rotation) — put `logrotate` (or
equivalent) in front of it, or point `LOG_PATH` at something your platform already rotates/ships
(e.g. stdout, captured by your container runtime). See [PRODUCTION_READINESS.md](PRODUCTION_READINESS.md)
for the full finding.

## 7. Scheduled jobs

### Mail worker (required when `MAIL_MAILER=smtp`)

Notification and password-reset emails are **not** sent during the API request: they are queued in
the `mail_queue` table and delivered by `bin/mail-worker.php`. Without the worker scheduled, email
simply piles up in the queue and nobody receives anything. Run it every minute:

```
# Linux cron
* * * * * cd /path/to/task-tracker-api && php bin/mail-worker.php >> storage/logs/mail-worker.log 2>&1

# Windows (XAMPP) Task Scheduler
schtasks /Create /SC MINUTE /MO 1 /TN "TaskTracker Mail" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\task-tracker-api\bin\mail-worker.php"
```

Or keep one long-running process under a supervisor: `php bin/mail-worker.php --loop` (restart it
after changing SMTP settings). `php bin/mail-worker.php --status` prints queue counts. Failed sends
retry with backoff and are marked `failed` after 5 attempts; `last_error` on the row says why.
With `MAIL_MAILER=log` the worker is not needed — emails are written to `storage/logs/mail/` at once.

### Attachment cleanup (recommended, daily)

Deleting a task, board or project keeps its uploaded files for 30 days in case it has to be restored by
hand. `bin/purge-attachments.php` removes the files of tasks deleted longer ago than that. Without it,
`storage/uploads/` only ever grows.

```bash
# Linux cron - 03:30 every night
30 3 * * * cd /path/to/task-tracker-api && php bin/purge-attachments.php >> storage/logs/purge.log 2>&1

# Windows (XAMPP) Task Scheduler
schtasks /Create /SC DAILY /ST 03:30 /TN "TaskTracker Attachment Cleanup" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\task-tracker-api\bin\purge-attachments.php"
```

`--dry-run` lists what would go without deleting anything; `--days=N` changes the grace period. It only
ever deletes inside `storage/uploads/`, and is safe to run repeatedly.

### Optional cleanup

Two cleanup queries exist but are not scheduled
anywhere — run them periodically (e.g. via a manual cron entry) if desired:
`RefreshTokenRepository::purgeExpired()`, `PasswordResetRepository::purgeExpired()`. Neither is
required for correctness; they only keep those two tables from growing unbounded.

## 8. Health check

Point your load balancer / orchestrator's health check at `GET /health` (outside `/api/v1`) — it
returns `503` if the database is unreachable, `200` otherwise. `GET /api/v1/ping` is a liveness
check with no dependency verification, for a faster/cheaper check if you need one.

## Sign-in cookie

The web app keeps its refresh token in an httpOnly cookie set by the API. For it to work:

- `CORS_ALLOW_CREDENTIALS=true`, and `CORS_ALLOWED_ORIGINS` lists the frontend's exact origin.
- Serve the API over **https** (the cookie is then `Secure` automatically).
- Frontend and API on the **same site** (e.g. `app.example.com` + `api.example.com`, or one domain)
  work with the default `REFRESH_COOKIE_SAMESITE=Strict`. On different sites, set it to `None`.

After deploying this change, users signed in under the old version are moved to the cookie
automatically on their next page load; nobody has to sign in again.

## Post-deploy checklist

- [ ] `GET /health` returns `200`
- [ ] `APP_DEBUG=false` and `APP_ENV=production` — confirm a deliberately-triggered error (e.g. a
      malformed request) does **not** include a `data.debug` block in the response
- [ ] Login from the real frontend origin succeeds (validates `CORS_ALLOWED_ORIGINS` and
      `FRONTEND_URL` are both correct)
- [ ] `storage/logs/` and `storage/cache/` are writable; `storage/cache/` was cleared on this
      deploy if `config/dependencies.php` changed
- [ ] `MAIL_MAILER=smtp` (not `log`) with real credentials, and a test email sends successfully via
      Settings → SMTP → Send test email
- [ ] The mail worker is scheduled (section 7) and `php bin/mail-worker.php --status` shows no
      growing `pending` count
- [ ] `JWT_SECRET` is unique to this environment (not reused from staging/dev)
- [ ] The demo workspace seed was **not** run against this database
