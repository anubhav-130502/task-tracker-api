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
- Ending every session of a user (password change or reset, suspension, sign-out everywhere,
  refresh-token reuse) also invalidates their access tokens at once (`token_version`).

### Browser clients: the refresh token is an httpOnly cookie

A request with `X-Requested-With: XMLHttpRequest` is in **cookie mode** (the Angular app sends it,
with `withCredentials`, on login / refresh / logout / change-password):

- The refresh token is set as an httpOnly cookie (`tt_refresh`, `SameSite=Strict`, path = the
  `/auth` endpoints) and is **left out of the response body** - page scripts never see it.
- `POST /auth/refresh` with an empty body uses the cookie; `POST /auth/logout` with an empty body
  ends the cookie's session only and clears the cookie.
- The cookie is read only in cookie mode. A cross-site page can't send that header without a CORS
  preflight, which only `CORS_ALLOWED_ORIGINS` pass.

Without the header (scripts, API clients) the refresh token stays in the JSON body as shown above.
A body `refresh_token` always takes precedence, which is also how a browser signed in under the old
localStorage scheme upgrades to the cookie on its first refresh.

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
| POST | `/auth/refresh` | – | Rotate a refresh token (body, or the cookie in cookie mode). |
| POST | `/auth/forgot-password` | – | Request a reset link. Always `200`; rate-limited per-IP. |
| POST | `/auth/reset-password` | – | Redeem a reset token (single-use). |
| GET | `/auth/me` | Bearer | The authenticated user. |
| POST | `/auth/logout` | Bearer | End one session (with `refresh_token`, or the cookie's in cookie mode) or all of them (no token, not cookie mode). |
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
| POST | `/projects/{id}/tasks/bulk` | One change to many of the project's issues: `{ "action": "update" \| "move" \| "delete", "task_ids": [...] (1-100), "changes": {...} }`. `update` takes `assignee_id`, `priority_id`, `due_date`, `type`, `sprint_id`, `epic_id`, `story_points`; `move` takes `board_status_id` (plus `resolution`, `assignee_id`, `spent_minutes` for the column's requirements) and puts cards at the bottom. Each issue goes through the same checks as a single edit; answers `{ "succeeded": [ids], "failed": [{ "id", "task_key", "message" }] }`. Issues of other projects are reported as failed and never touched |
| GET | `/projects/{id}/epics` | The project's epics with progress: `issue_count`, `done_count`, `points`, `done_points`, `is_closed` |
| GET | `/boards/{id}/backlog` | The backlog screen: `sprints` (unfinished, running first, each with totals and `issues`), `backlog` (open top-level non-epic issues in no sprint, by priority), `epics` |
| GET | `/boards/{id}/sprints` | Unfinished sprints with totals, no issues (for pickers) |
| POST | `/boards/{id}/sprints` | Create a planned sprint (scrum boards; board editors): `{ name?, goal?, start_date?, end_date? }`. A blank name becomes `<CODE> Sprint N` |
| PATCH | `/sprints/{id}` | Rename, change the goal or dates (a completed sprint keeps its dates) |
| DELETE | `/sprints/{id}` | Planned sprints only; their issues return to the backlog |
| POST | `/sprints/{id}/start` | Start a planned sprint: one running sprint per board, at least one issue, both dates required (default today + 14 days). Records `committed_points` |
| POST | `/sprints/{id}/complete` | Complete the running sprint: `{ move_to: sprintId \| null }` sends unfinished issues (and their subtasks) to a planned sprint or the backlog. Records `completed_points` (resolved as done) and `incomplete_points`; answers with `moved_issues` |
| GET | `/sprints/{id}/report` | Burndown of a started sprint: `days: [{ date, remaining, ideal }]` (`remaining` null for days to come, `ideal` null after the end), plus `committed` and current `scope` |
| GET | `/boards/{id}/velocity` | Committed vs completed points of the last 7 completed sprints, with the `average` completed |
| GET / POST | `/projects/{id}/labels` | List / create labels |

Boards & tasks — `BoardPolicy`/`TaskPolicy` delegate to the parent project:

| Method | Path | Purpose |
| --- | --- | --- |
| GET / PUT / DELETE | `/boards/{id}` | Show / update / delete |
| PATCH | `/boards/{id}/set-default` | Mark as the project's default board |
| GET / POST / DELETE | `/boards/{id}/members` | List / add / remove |
| POST | `/boards/{id}/statuses` | Add a column (`name`, `category`, `color`, `wip_limit`, `is_default`, `is_final`); goes last. Same permission as editing the board. Every column call answers with the board's full `statuses` list |
| PUT / PATCH | `/boards/{id}/statuses/{statusId}` | Change a column; absent fields keep their value. `wip_limit: null` (or 0) removes the limit; it is shown as a warning, never enforced. `required_fields`: any of `assignee`, `spent_time`, `resolution` - what a card must have to be moved INTO the column. Turning `is_final` on or off stamps / clears `completed_at` on the column's cards. The default column can't be un-defaulted, only replaced |
| PUT | `/boards/{id}/transitions` | The board's workflow: `{ "transitions": [{ "from_status_id": 1, "to_status_ids": [2, 3] }] }`. A column not listed is unrestricted; `[]` lifts every restriction. Board show returns it as `transitions`. Deleting a column re-points rules that led to it at the column its cards went to |
| PUT | `/boards/{id}/statuses/order` | `{ "status_ids": [...] }`: every column of the board, left to right |
| DELETE | `/boards/{id}/statuses/{statusId}?move_to={otherId}` | Delete a column. `move_to` is required when it has cards (completed ones included): they go to the end of that column. The last column can't be deleted |
| GET / POST | `/boards/{id}/tasks` | Unpaginated task list for the Kanban view / create a card. Cards completed more than 14 days ago are left out; add `?include_old_done=1` to include them. The response carries a `version`; send it back as `?version=...` and, if no card changed, the answer is just `{ "unchanged": true, "version": ... }` (how an open board polls for other people's changes; the version covers the board's columns too) |
| GET | `/tasks` | One person's tasks across every non-archived project the caller can see, paginated. `assignee_id` defaults to the caller; `state` is `open` (default), `closed` or `all`. Also `search`, `priority_id`, `type`, `sort` (default `due_date`), `direction`, `page`, `per_page` |
| GET | `/tasks/assignees` | The people `/tasks` can show the caller: `id`, `full_name`, `open_tasks` |
| GET / PUT / PATCH / DELETE | `/tasks/{id}` | Show / update / delete. PUT and PATCH are both partial updates: a field left out keeps its value, an explicit `null` clears it. `spent_minutes` records time spent. `parent_task_id` makes a card a subtask (same board, one level: a subtask has no subtasks); `null` detaches it. A closed card's `resolution` can be changed here (not set on an open card, nor cleared on a closed one). Show includes `parent`, `subtasks`, and `subtask_count` / `subtasks_done` (also on board and list cards). Deleting a card deletes its subtasks |
| PATCH | `/tasks/{id}/move` | Change column and/or position (drag-and-drop). Moving to another column must be allowed by the board's workflow, and the card must meet the destination's `required_fields`; the request may supply `assignee_id`, `spent_minutes` and `resolution` for that. Everything missing is reported in one 422 (fields `assignee_id`, `spent_minutes`, `resolution`). Entering a done (`is_final`) column records a `resolution` (`done`, `wont_do`, `duplicate`, `cannot_reproduce`; `done` unless sent, or required); leaving one clears it. Reordering within a column is never restricted |
| POST | `/tasks/{id}/attachments` | Upload (20MB limit, server-side MIME sniffing) |
| GET | `/tasks/key/{KEY-123}` | One issue by its key, case-insensitive (the `/browse/KEY-123` page). Same response as `/tasks/{id}` |
| GET / POST | `/tasks/{id}/links` | Links to other issues / add one: `{ "relation": "blocks" \| "is_blocked_by" \| "relates" \| "duplicates" \| "is_duplicated_by", "target_key": "TT-12" }` (or `target_task_id`). Adding counts as editing this issue. Each link reads from the asking issue's side (`relation`, `label`) with a summary of the other `task`. Links may cross projects, but are only shown to people who can see the other end. Show includes `links` |
| DELETE | `/task-links/{id}` | Remove a link; allowed to anyone who may edit either issue |
| GET | `/tasks/{id}/watchers` | `{ "watchers": [{ id, full_name }], "is_watching": bool }`. Show includes both |
| POST / DELETE | `/tasks/{id}/watch` | Watch / stop watching, for yourself; answers like the GET. Watchers are notified like the reporter and assignee (moves, completion, due date changes, comments) while they can still see the project. Commenting starts watching |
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

## Resolutions and reports

A card is **open** while `resolution` is null, and **closed** once it is in a done column. Only
`resolution = "done"` counts as completed work: the dashboard's and reports' completed counts, the
completion trend and the "completed tasks" report. Cards closed any other way (won't do, duplicate,
cannot reproduce) are neither completed nor open/overdue; project progress reports them as
`closed_other_tasks` and leaves them out of `percent_complete`.

## Planning: story points, epics and sprints

- `story_points` (0-999, rounded to the half point) can be set on any issue. Only top-level issues
  count toward sprint, epic and velocity totals.
- `epic_id` links an issue to an epic of the same project. Epics and subtasks can't have one;
  making an epic anything else (or deleting it) unlinks its issues. `GET /tasks/{id}` of an epic
  includes `epic_issues`.
- `sprint_id` plans an issue into an unfinished sprint of its own board (`null` = backlog). It is
  an issue edit, so anyone who may edit the issue may plan it; running sprints needs board-edit
  rights. Epics are never planned, subtasks always follow their parent, and a completed sprint
  can't be planned into.
- A **scrum** board's `GET /boards/{id}/tasks` returns only the running sprint's cards (none between
  sprints), and `GET /boards/{id}` includes `active_sprint`. Starting or completing a sprint changes
  the board's live-update version.
