# API Documentation

Base URL: `{APP_URL}/api/v1` (local: `http://localhost:8080/api/v1`). Two routes live outside the
`/api/v1` group: `GET /` (discovery) and `GET /health` (readiness probe).

## Architecture

Every request flows through one direction only:

```
HTTP → Middleware → Controller → Service → Repository → PDO
                        ↑           ↓
                    Validator     Model
```

| Layer | Directory | Responsibility |
| ----- | --------- | --------------- |
| Controllers | `src/Controllers` | Parse the request, delegate, shape the response. No SQL, no business rules. |
| Services | `src/Services` | Business rules, authorization (via Policy classes), transactions. |
| Repositories | `src/Repositories` | All database access, 100% prepared statements. |
| Validators | `src/Validators` | Per-endpoint request-shape rules, throws `422` on failure. |
| Middleware | `src/Middleware` | Auth, role gating, CORS, request ID, JSON body parsing. |

Middleware pipeline (Slim runs it LIFO): `CORS → RequestId → ErrorHandling → Routing →
JsonBodyParser → route handler`.

## Response envelope

**Every** response — success, validation failure, 404, or unhandled crash — uses the same
four-key shape:

```json
{
  "success": true,
  "message": "Task created.",
  "data": {},
  "errors": []
}
```

- `data` is an object (`{}` when empty) or an array for collections; paginated list endpoints
  nest the collection and pagination metadata inside it (see below).
- `errors` is a flat list of `{ "field": "...", "message": "..." }` — populated on `422`.
- When `APP_DEBUG=true` **and** `APP_ENV` is not `production`, unexpected-error responses attach
  exception detail under `data.debug` (type, message, file, line, trace) — the envelope shape
  never changes between environments, only whether `data.debug` is present.

## Authentication

`Authorization: Bearer <access_token>` on every protected route. Tokens come from `POST
/auth/login` or `POST /auth/refresh`:

```json
{ "token_type": "Bearer", "access_token": "...", "expires_in": 3600,
  "refresh_token": "...", "refresh_expires_in": 1209600, "user": { "...": "..." } }
```

- Access tokens are short-lived (1h default) and stateless — never stored server-side.
- Refresh tokens are long-lived (14d default) and **rotate on every use**: the presented token is
  revoked and the response carries a new one. Presenting an already-rotated (i.e. reused) token
  revokes every session for that user — the standard response to a suspected token leak.
- `AuthMiddleware` reloads the user from the database on every request (not just checking the JWT
  signature), so a suspension takes effect immediately rather than waiting out the token's expiry.

## Status codes

| Code | Meaning |
| --- | --- |
| 200 | Success (read, update, delete, action) |
| 201 | Resource created |
| 400 | Malformed JSON body |
| 401 | Missing/invalid/expired token, or bad credentials |
| 403 | Authenticated but not permitted (role or ownership check failed) |
| 404 | Resource not found (or not visible to the caller — see note below) |
| 405 | Method not allowed on this route |
| 422 | Validation failure — see `errors` array |
| 429 | Rate limited (login, forgot-password — see ENVIRONMENT.md) |
| 500 | Unhandled server error |
| 503 | `/health` only — database unreachable |

**IDOR note:** resources outside a caller's visibility (e.g. a task in a project they're not a
member of) return `404`, not `403` — this avoids confirming a resource's existence to someone who
shouldn't know about it.

## Pagination

List endpoints that paginate accept `page` (default 1) and `per_page` (default/max vary by
endpoint) query params and return:

```json
{
  "data": {
    "items": [ ... ],
    "pagination": { "current_page": 1, "per_page": 20, "total": 57, "last_page": 3 }
  }
}
```

Sortable endpoints accept `sort` against a per-resource allow-list (invalid values silently fall
back to a safe default — they're never interpolated into SQL).

## Endpoints

Auth — all public except where noted:

| Method | Path | Auth | Purpose |
| --- | --- | --- | --- |
| POST | `/auth/login` | – | Exchange credentials for a token pair. Rate-limited per-account and per-IP. |
| POST | `/auth/refresh` | – | Rotate a refresh token. |
| POST | `/auth/forgot-password` | – | Request a reset link. Always `200`; rate-limited per-IP. |
| POST | `/auth/reset-password` | – | Redeem a reset token (single-use). |
| GET | `/auth/me` | Bearer | The authenticated user. |
| POST | `/auth/logout` | Bearer | End one session (with `refresh_token`) or all of them (without). |
| POST | `/auth/change-password` | Bearer | Change password while signed in; issues a fresh token pair. |

Users — Admin/Manager only:

| Method | Path | Purpose |
| --- | --- | --- |
| GET / POST | `/users` | List (paginated, filterable) / create |
| GET / PUT / DELETE | `/users/{id}` | Show / update / soft-delete |
| PATCH | `/users/{id}/activate`, `/deactivate`, `/restore` | Lifecycle transitions |
| POST | `/users/{id}/reset-password` | Admin-triggered reset |

Projects — open to every authenticated user; per-project visibility enforced by `ProjectPolicy`:

| Method | Path | Purpose |
| --- | --- | --- |
| GET / POST | `/projects` | List (scoped to what the caller can see) / create |
| GET / PUT / DELETE | `/projects/{id}` | Show / update / soft-delete |
| PATCH | `/projects/{id}/archive`, `/unarchive` | Lifecycle |
| GET / POST | `/projects/{id}/members` | List / add a member |
| PUT / DELETE | `/projects/{id}/members/{userId}` | Change role / remove |
| GET / POST | `/projects/{id}/boards` | List / create boards in the project |
| GET | `/projects/{id}/tasks` | Paginated, filterable, sortable cross-board task list |
| GET / POST | `/projects/{id}/labels` | List / create labels |

Boards & tasks — `BoardPolicy`/`TaskPolicy` delegate to the parent project:

| Method | Path | Purpose |
| --- | --- | --- |
| GET / PUT / DELETE | `/boards/{id}` | Show / update / delete |
| PATCH | `/boards/{id}/set-default` | Mark as the project's default board |
| GET / POST / DELETE | `/boards/{id}/members` | List / add / remove |
| GET / POST | `/boards/{id}/tasks` | Unpaginated task list for the Kanban view / create a card |
| GET / PUT / DELETE | `/tasks/{id}` | Show / update / delete |
| PATCH | `/tasks/{id}/move` | Change column and/or position (drag-and-drop) |
| POST | `/tasks/{id}/attachments` | Upload (20MB limit, server-side MIME sniffing) |
| GET / POST | `/tasks/{id}/comments` | List / add a comment (Markdown + `@[Name]` mentions) |
| GET | `/tasks/{id}/activity` | Activity/audit trail for the task |

Attachments & comments:

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/attachments/{id}/download` | Streams the file; re-checks `TaskPolicy` before reading disk |
| DELETE | `/attachments/{id}` | Delete |
| PUT / DELETE | `/comments/{id}` | Edit / delete (author or elevated role) |

Notifications — always scoped to the caller, no id-based access to another user's inbox:

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/notifications` | Paginated inbox |
| GET | `/notifications/unread-count` | Badge count |
| PATCH | `/notifications/read-all`, `/{id}/read` | Mark read |

Dashboard & search:

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/dashboard` | Personal summary: counts, chart data, recent activity |
| GET | `/search?q=...` | FULLTEXT search across projects/tasks/users/comments/labels |

Reports — visibility mirrors `ProjectPolicy`, except Employee Workload (Admin/Manager only):

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/reports/project-progress` | Per-project completion stats |
| GET | `/reports/employee-workload` | Per-user assigned/in-progress/completed/overdue counts |
| GET | `/reports/{completed-tasks\|pending-tasks\|overdue-tasks}` | Paginated task-list reports |
| GET | `/reports/{type}/export?format={csv\|xlsx\|pdf}` | Export any of the five report types |

Reference data — GET open to all signed-in users, mutations Admin-only:

| Method | Path |
| --- | --- |
| GET/POST/PUT/DELETE | `/roles` |
| GET/POST/PUT/DELETE | `/priorities` |
| GET/POST/PUT/DELETE | `/status-templates` |
| GET | `/permissions` (read-only capability reference, not editable) |

Settings — Admin-only:

| Method | Path | Purpose |
| --- | --- | --- |
| GET / PUT | `/settings/smtp` | View / update SMTP config (overrides `.env` defaults) |
| POST | `/settings/smtp/test` | Send a live test email; surfaces the real SMTP error on failure |
| GET / PUT | `/settings/application` | App name, support email, timezone |

Operational:

| Method | Path | Auth | Purpose |
| --- | --- | --- | --- |
| GET | `/` | – | Discovery document (name, version, endpoint hints) |
| GET | `/health` | – | `200` when the database is reachable, `503` otherwise |
| GET | `/api/v1/ping` | – | Liveness only, no dependency checks |

## Validation

Requests are checked against a per-endpoint rule set before reaching a Service; failures throw a
`ValidationException`, rendered as `422` with one entry per failed field:

```json
{ "success": false, "message": "The given data was invalid.", "data": {},
  "errors": [ { "field": "email", "message": "The email field must be a valid email address." } ] }
```

Rule vocabulary: `required`, `nullable`, `string`, `integer`, `numeric`, `boolean`, `array`,
`email`, `url`, `uuid`, `date`, `min`, `max`, `between`, `in`, `not_in`, `regex`, `same`,
`different`, `confirmed`, `password` (8+ chars, upper, lower, digit). Only fields declared in an
endpoint's rule set are ever forwarded to a Service — unexpected input never reaches the database.

## Errors worth knowing about

- Unknown email vs. wrong password on login return the **identical** `401` message and take the
  same time (a dummy bcrypt verify runs either way) — this prevents account enumeration.
- `forgot-password` always returns `200` regardless of whether the address exists, for the same
  reason.
- `429` is returned by login (per-account **and** per-IP) and forgot-password (per-IP) once the
  configured attempt ceiling is hit inside the rolling window — see ENVIRONMENT.md.
