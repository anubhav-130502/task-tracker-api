# Environment Documentation (Backend)

Everything is read from `.env` via `config/settings.php`. Nothing else in the codebase reads
`$_ENV`/`getenv()` directly. Copy `.env.example` to `.env` and fill it in — every variable below is
read exactly once, into the `settings` container entry; grep `config/settings.php` if you need to
trace where a value ends up.

### Application

| Variable | Default | Notes |
| --- | --- | --- |
| `APP_NAME` | `Task Tracker API` | Shown in the `/` discovery response and email "from name" fallback. |
| `APP_ENV` | `local` | `local` \| `testing` \| `production`. Gates debug output and container compilation — see below. |
| `APP_DEBUG` | `true` | **Must be `false` in production.** Even if left `true`, `config/settings.php` force-disables detailed error output whenever `APP_ENV=production` (defence in depth), but don't rely on that — set both correctly. |
| `APP_URL` | `http://localhost:8080` | Informational; not used to build links (see `FRONTEND_URL` for that). |
| `APP_VERSION` | `1.0.0` | Surfaced in `/` and `/health`. |
| `APP_TIMEZONE` | `UTC` | Applied via `date_default_timezone_set()` at boot. Keep this `UTC` unless you also audit every `NOW()`/date computation in the Repositories. |
| `APP_BASE_PATH` | *(empty)* | Set this when the app is reached through a subfolder instead of the domain root - e.g. `/taskio` when the site is `rxconnect.space/taskio/api/...`. Passed straight to `$app->setBasePath()`; without it, Slim compares the *full* request path against routes registered as `/api/v1/...` and every request 404s with "The requested endpoint does not exist." Leave blank when the API is mounted at the domain root. |

### Database (PDO)

| Variable | Default | Notes |
| --- | --- | --- |
| `DB_DRIVER` | `mysql` | Must be `mysql` (MySQL 8+ or MariaDB 10.4+). The schema and queries use MySQL-only features - FULLTEXT search, `ON DUPLICATE KEY`, `INET6_ATON`, `CONVERT_TZ` - so other databases are not supported. |
| `DB_HOST` | `127.0.0.1` | |
| `DB_PORT` | `3306` | XAMPP's phpMyAdmin talks to MariaDB on 3306, a *different* server from a standalone MySQL install (often 3307) — point this at whichever one you're actually running. |
| `DB_DATABASE` | `task_tracker` | Created by `php bin/migrate.php create-database` if missing. |
| `DB_USERNAME` / `DB_PASSWORD` | `root` / *(empty)* | Use a least-privilege application user in production, not `root`. |
| `DB_CHARSET` / `DB_COLLATION` | `utf8mb4` / `utf8mb4_unicode_ci` | Matches every migration; don't change without a full re-migration. |

### JWT

| Variable | Default | Notes |
| --- | --- | --- |
| `JWT_SECRET` | `change-me-to-a-64-char-random-string` | **Must be replaced.** `TokenService` throws a hard `RuntimeException` if this placeholder is still set, so the app refuses to start insecurely. Generate with `php -r "echo bin2hex(random_bytes(32));"`. |
| `JWT_ALGO` | `HS256` | Pinned server-side; not read from the token header, so there is no algorithm-confusion vector. |
| `JWT_ISSUER` / `JWT_AUDIENCE` | `task-tracker-api` / `task-tracker-web` | Validated on every decode. |
| `JWT_ACCESS_TTL` | `3600` (1h) | Access token lifetime, seconds. |
| `JWT_REFRESH_TTL` | `1209600` (14d) | Refresh token lifetime, seconds. Rotated on every use — see API_DOCUMENTATION.md. |
| `JWT_LEEWAY` | `10` | Clock-skew tolerance, seconds. |
| `REFRESH_COOKIE_SAMESITE` | `Strict` | The browser app's refresh token lives in an httpOnly cookie. `Strict` works whenever the frontend and API share a site (same registrable domain - ports don't matter). Use `None` only for a frontend on a different site; it forces `Secure`. |
| `REFRESH_COOKIE_SECURE` | `auto` | `auto` = on when `APP_URL` is https. Must be on in production. |
| `REFRESH_COOKIE_PATH` / `REFRESH_COOKIE_DOMAIN` | *(derived)* / *(none)* | Path defaults to the auth endpoints' own path (e.g. `/api/v1/auth`), so the cookie is not sent with every request. |
| `REFRESH_COOKIE_NAME` | `tt_refresh` | |

### Security

| Variable | Default | Notes |
| --- | --- | --- |
| `BCRYPT_COST` | `12` | `password_hash()` work factor. Raise as hardware improves; existing hashes rehash automatically on next login. |
| `PASSWORD_RESET_TTL` | `3600` | Reset link lifetime, seconds. |
| `PASSWORD_RESET_THROTTLE` | `60` | Minimum seconds between reset requests **for the same account**. |
| `EXPOSE_RESET_TOKEN` | `true` | Dev convenience: returns the raw reset token in the API response so the flow works without a mailer. **Forced off automatically whenever `APP_ENV=production`** regardless of this value — verified in `config/settings.php`. Still, set it `false` explicitly outside local dev. |
| `THROTTLE_WINDOW` | `900` (15m) | Rolling window shared by the three rate limits below. |
| `LOGIN_MAX_ATTEMPTS_PER_ACCOUNT` | `5` | Failed logins allowed for one account **from one IP** inside the window before `429`. Blocks only that IP, so an attacker cannot lock the real user out from elsewhere. |
| `LOGIN_MAX_ATTEMPTS_PER_IP` | `20` | Failed logins allowed from one IP (across any account) inside the window. |
| `LOGIN_MAX_ATTEMPTS_PER_ACCOUNT_GLOBAL` | `50` | Failed logins allowed for one account across **all** IPs inside the window - the backstop against a distributed attack on a single account. Only failures count toward any of these limits. |
| `PASSWORD_RESET_MAX_ATTEMPTS_PER_IP` | `10` | Forgot-password requests allowed from one IP inside the window, independent of the per-account throttle above. |

### Mail (PHPMailer)

| Variable | Default | Notes |
| --- | --- | --- |
| `MAIL_MAILER` | `log` | `log` writes rendered HTML to `storage/logs/mail/` instead of sending — safe default for any environment without real SMTP credentials. Set to `smtp` to actually send. |
| `MAIL_HOST` / `MAIL_PORT` | `smtp.mailtrap.io` / `587` | Placeholder; point at your real SMTP relay. |
| `MAIL_USERNAME` / `MAIL_PASSWORD` | *(empty)* | SMTP credentials. |
| `MAIL_ENCRYPTION` | `tls` | `tls` \| `ssl` \| empty (no encryption — do not use over a public network). |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | `no-reply@tasktracker.test` / `Task Tracker` | |
| `FRONTEND_URL` | `http://localhost:4200` | Base URL used to build "View task" links inside emails — the Angular app, not this API. **Must be updated to the production frontend origin.** |

These defaults can be overridden at runtime from the Settings → SMTP admin page, which persists to
the `settings` table and takes precedence over `.env` (see `SettingsRepository::forGroup`).

### CORS

| Variable | Default | Notes |
| --- | --- | --- |
| `CORS_ALLOWED_ORIGINS` | `http://localhost:4200,http://127.0.0.1:4200` | Comma-separated. **Must list the real production frontend origin(s)** — there is no wildcard fallback with credentials enabled. |
| `CORS_ALLOWED_METHODS` | `GET,POST,PUT,PATCH,DELETE,OPTIONS` | |
| `CORS_ALLOWED_HEADERS` | `Content-Type,Authorization,X-Requested-With,X-Request-Id` | |
| `CORS_EXPOSED_HEADERS` | `X-Request-Id,Content-Disposition` | `Content-Disposition` must stay exposed — it carries the export filename; without it the browser's fetch/XHR can't read it cross-origin even though the header is present. |
| `CORS_ALLOW_CREDENTIALS` | `true` | Must be `true`: the app's auth calls (login, refresh, logout, change-password) carry the refresh-token cookie. API requests themselves still use `Authorization: Bearer`. |
| `CORS_MAX_AGE` | `86400` | Preflight cache, seconds. |

### Logging

| Variable | Default | Notes |
| --- | --- | --- |
| `LOG_NAME` | `app` | Monolog channel name. |
| `LOG_PATH` | `storage/logs/app.log` | Single flat file via `StreamHandler` — **not** rotated. See PRODUCTION_READINESS.md for the recommendation to switch to a `RotatingFileHandler` (or ship to a log aggregator) before this grows unbounded in production. |
| `LOG_LEVEL` | `debug` | `debug`\|`info`\|`notice`\|`warning`\|`error`\|`critical`\|`alert`\|`emergency`. Use `info` or `warning` in production to cut noise/volume. |

### Environment-driven behaviour worth knowing

- `APP_ENV=production` additionally enables PHP-DI **container compilation** into
  `storage/cache/` (see `config/bootstrap.php`) — a real performance win in production, but it
  means `storage/cache/` must be cleared on every deploy that changes `config/dependencies.php`.
- `.env` is git-ignored; only `.env.example` is committed. Never commit a real `JWT_SECRET` or
  SMTP password.

> The Angular frontend has no `.env` of its own — it bakes `apiUrl` into the build at compile time
> via `src/environments/*.ts`. See that repo's own `ENVIRONMENT.md` if you need to point a build
> at a non-default API host.
