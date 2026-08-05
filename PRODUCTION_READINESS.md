# Production Readiness Review (Backend)

Scope: this API only. The companion Angular frontend has its own `PRODUCTION_READINESS.md`
covering Responsive UI and Accessibility (both frontend-only concerns) plus its own
Performance/Error-Handling findings.

Method: full-codebase review. This is a **verification** pass — findings are reported with
severity and exact locations; nothing here was auto-fixed except where noted under "Already
addressed."

Severity key: **Critical** (blocks a core workflow or is actively exploitable) · **High** (should
fix before/shortly after launch) · **Medium** (should fix soon, not launch-blocking) · **Low**
(polish/hardening).

## Already addressed this cycle

- **Security (Critical/High):** no brute-force protection on login or forgot-password. Added a
  DB-backed fixed-window rate limiter — per-account + per-IP on login, per-IP on forgot-password
  (see `RateLimiterService`, `rate_limits` table, [ENVIRONMENT.md](ENVIRONMENT.md#security)).
- **Security (Low):** suppressed `mime_content_type()` failures now logged instead of silently
  swallowed; export temp files moved from the shared system temp dir into the app's own
  `storage/cache`; `label_ids` array capped at 100 entries; mention notifications per comment
  capped at 20.
- **Performance (High):** `TaskLabelRepository::sync()` batched into one multi-row INSERT instead
  of N. `TaskRepository::reorder()` batched into one `CASE WHEN` UPDATE instead of one per card.
- **SQL injection, XSS-adjacent output escaping, file-upload security, request validation:**
  reviewed in full — no confirmed vulnerabilities. Every repository uses parameterized queries
  with a whitelisted sort column; file uploads are content-sniffed server-side with no
  client-trusted extension/MIME.

Everything below is **new** findings from this review pass, not yet fixed.

## Error Handling

| Severity | Finding | Location |
| --- | --- | --- |
| Low | `SettingsController::testSmtp`'s catch block converts a `PHPMailerException` into a `422` but doesn't log it — the one flow meant to surface real SMTP delivery problems to an admin leaves no server-side trail. | `src/Controllers/SettingsController.php:47-51` |

Confirmed clean: `display_error_details` is correctly forced off whenever `APP_ENV=production`
regardless of `APP_DEBUG` (verified end-to-end through `HttpErrorHandler` and `ShutdownHandler`,
not just by comment); no `catch` block anywhere in `src/Services`/`src/Controllers` silently
swallows an exception without logging or rethrowing; a raw `PDOException` (e.g. a constraint
violation that reaches the generic handler) never leaks SQL text to the client in production.

## Logging

| Severity | Finding | Location |
| --- | --- | --- |
| High | Authorization failures (`ForbiddenException`) are never logged anywhere — every 403 throw site (auth/role middleware, role/settings/permission services) converts silently to a JSON response with no audit trail of privilege-escalation attempts. | `Middleware/AuthMiddleware.php:59,63`, `Middleware/RoleMiddleware.php:70,74,78`, `RoleService.php:113,145`, `SettingsService.php:142` |
| High | `RoleService`, `SettingsService`, `PriorityService`, and `StatusTemplateService` have no logger at all — role changes, SMTP credential changes, and application-settings changes (all sensitive, admin-only) are completely unlogged, unlike every other mutating service. | `src/Services/RoleService.php`, `src/Services/SettingsService.php`, `src/Services/PriorityService.php`, `src/Services/StatusTemplateService.php` |
| Medium | `storage/logs/app.log` is a single flat file via `StreamHandler` with no rotation — unbounded growth in production. | `config/dependencies.php:47` |

Confirmed clean: no plaintext secrets (passwords, raw tokens, JWTs) appear in any logger context
array checked across Auth/PasswordReset/Mail/Task/User/Project/Board services.

## Validation

No new findings — reviewed in full during the earlier security-focused pass. Every endpoint's
input is checked against a declared rule set before it can reach a Service; unexpected fields never
survive to the database; the one gap found then (`label_ids` with no upper bound) is already fixed.

## Security

No new findings — see "Already addressed" above for what this cycle's earlier pass covered
(rate limiting, upload hardening) and confirmed clean (SQLi, IDOR/authorization, JWT/session
handling, password policy).

## API Consistency

| Severity | Finding | Location |
| --- | --- | --- |
| Medium | The same user entity is represented two different shapes depending on context: `User::toArray()` returns the full profile (role, status, avatar, job title, timestamps), but the same user embedded as a task's assignee/reporter or a project's owner is a hand-built narrower shape (id, name, email only). A consumer rendering a "user chip" generically from either source will see fields missing depending on where the user came from. | `src/Models/User.php:77-96` vs `src/Models/Task.php:62-78`, `src/Models/Project.php:58-65` |
| Low | `AbstractController::noContent()` is dead code — named/documented as a `204` helper but actually returns `200`, and is never called anywhere (every DELETE endpoint calls `ok()` directly instead, which is at least internally consistent). Worth removing to avoid future confusion. | `src/Controllers/AbstractController.php:30-33` |

Confirmed clean: every controller routes through the same `{success, message, data, errors}`
envelope (the only non-JSON responses — file download, report export — are correct, deliberate
exceptions); status codes are consistent (201 for every true creation, 200 for session/action
endpoints); pagination shape and query param names (`page`, `per_page`, `sort`) are identical
across every paginated/sortable endpoint; route naming/nesting in `config/routes.php` is
consistent throughout.

## Performance

No new backend findings beyond the earlier pass — N+1 queries, missing indexes, and unbounded
queries were all checked then and found clean or already addressed (see "Already addressed"
above).

---

## Suggested priority order

1. Log authorization failures and wire logging into Role/Settings/Priority/StatusTemplate services
   (High × 2) — both are small, additive changes (inject the existing `LoggerInterface`).
2. Add rotation to `storage/logs/app.log` (Medium) — switch `StreamHandler` to
   `RotatingFileHandler`, or ship logs to something that already rotates.
3. Reconcile the `User` resource shape between `toArray()` and its embedded forms (Medium).
4. Remove the dead `noContent()` helper, log `testSmtp`'s catch (Low).
