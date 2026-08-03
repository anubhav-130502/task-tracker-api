# Task Tracker — Database Design

MySQL 8.0, InnoDB, `utf8mb4` / `utf8mb4_unicode_ci` throughout.
**19 tables · 39 foreign keys · 98 indexes · 1 check constraint.**

The migrations in [`migrations/`](migrations/) are the single source of truth; there is no separate
consolidated dump to drift out of sync.

---

## 1. Entity relationships

```
                    ┌─────────┐
                    │  roles  │──────────────┐
                    └────┬────┘              │ per-project role
                         │ global role       │
                         ▼                   │
   ┌───────────────┐  ┌───────┐  ┌───────────┴──────┐
   │password_resets│◄─│ users │─►│ project_members  │
   ├───────────────┤  └───┬───┘  └────────┬─────────┘
   │refresh_tokens │◄─────┤               │ M:N
   └───────────────┘      │ owns          ▼
                          └──────────►┌──────────┐
                                      │ projects │
                                      └────┬─────┘
                    ┌──────────────────────┼──────────────────────┐
                    ▼                      ▼                      ▼
              ┌──────────┐           ┌──────────┐         ┌───────────────┐
              │  boards  │           │  labels  │         │ activity_logs │
              └───┬──┬───┘           └────┬─────┘         └───────────────┘
                  │  │ 1:N                │
                  │  ▼                    │ M:N via task_labels
                  │ ┌────────────────┐    │
                  │ │ board_statuses │    │
                  │ └────────────────┘    │
                  │ 1:N                    │
                  ▼                        │
           ┌──────────────┐                │
           │ board_members│  (subset of project_members - see §7)
           └──────────────┘                │
                                            │
              ┌─────────┐◄─────────────────┘         ┌────────────┐
              │  tasks  │───────────────────────────│ priorities │
              └────┬────┘  ▲   self-ref (subtasks)  └────────────┘
                   │       └──┘
        ┌──────────┼──────────────┬────────────────┐
        ▼          ▼              ▼                ▼
  ┌──────────┐ ┌─────────────┐ ┌───────────────┐ ┌────────────────────────┐
  │ comments │ │ attachments │ │ notifications │ │ board_status_templates │
  └────┬─────┘ └──────▲──────┘ └───────────────┘ │  (copied into a new    │
       │ self-ref     │ task XOR comment          │   board's statuses)    │
       └──┘           └───────────────────────────┴────────────────────────┘
```

`tasks` also has a direct `board_id` foreign key (omitted above to keep the diagram
readable) — `boards` connects to `tasks` the same way `projects` does.

### Relationship reference

| From | To | Type | Meaning |
| --- | --- | --- | --- |
| `users` | `roles` | N:1 | Global privilege level |
| `project_members` | `users`, `projects`, `roles` | M:N + attribute | Membership **and** the role held *in that project* |
| `projects` | `users` (`owner_id`) | N:1 | Exactly one owner |
| `boards` | `projects` | 1:N | A project has many boards |
| `board_statuses` | `boards` | 1:N | The columns of one board |
| `board_members` | `boards`, `users` | M:N | A subset of the project's own members, scoped to one board |
| `tasks` | `projects`, `boards`, `board_statuses`, `priorities` | N:1 | Placement and classification |
| `tasks` | `tasks` (`parent_task_id`) | self 1:N | Subtasks |
| `tasks` | `users` (`reporter_id`, `assignee_id`) | N:1 ×2 | Who raised it / who owns it |
| `task_labels` | `tasks`, `labels` | M:N | Tagging |
| `labels` | `projects` | 1:N | Labels are project-scoped, not global |
| `comments` | `tasks`, `users` | N:1 | Discussion |
| `comments` | `comments` | self 1:N | Threaded replies |
| `attachments` | `tasks` **XOR** `comments` | N:1 | Exactly one owner, enforced by CHECK |
| `activity_logs` | `users`, `projects` | N:1 | Audit trail |
| `notifications` | `users` ×2, `projects`, `tasks` | N:1 | Recipient + actor |
| `password_resets`, `refresh_tokens` | `users` | 1:N | Auth artefacts |

### Roles are used at two levels

`roles` is referenced by both `users.role_id` (global) and `project_members.role_id` (per project).
That is intentional and avoids a second, near-identical role vocabulary: a global **Employee** can
still be the **Manager** of one project. Authorisation compares `roles.level` (Admin 100 >
Manager 50 > Employee 10) rather than matching names, so adding a role never means editing `if`
chains.

---

## 2. Normalisation

The schema is in **3NF**, with two deliberate, documented exceptions.

**3NF holds because:**
- Every table has a surrogate `BIGINT UNSIGNED` primary key; all non-key columns depend on it.
- Repeating groups are extracted into their own tables — a task's labels live in `task_labels`,
  not in a comma-separated column.
- Lookup values that would otherwise repeat as text (`roles`, `priorities`, `board_statuses`) are
  reference tables joined by id, so renaming "Highest" to "Critical" is one `UPDATE`.
- `task_labels` is a pure junction whose composite primary key `(task_id, label_id)` *is* the
  uniqueness rule — no surrogate key, no redundancy.

**Deliberate denormalisation #1 — `tasks.project_id`.**
`board_id` already implies the project. `project_id` is stored anyway because virtually every
authorisation check and list query filters by project, and the alternative is joining through
`boards` on every request. The application writes both columns from the same board row.

**Deliberate denormalisation #2 — `activity_logs.project_id` and `.subject_type`/`.subject_id`.**
The subject pointer is polymorphic with no foreign key. This is the one place that trade-off is
correct: an audit row must outlive the thing it describes, which an FK would actively prevent.
`project_id` is duplicated so a project activity feed needs no joins.

`priorities` is a table rather than an `ENUM` on `tasks` because priorities carry presentation data
(colour, icon), need a sort order independent of their labels, and can be reordered without an
`ALTER TABLE` on the largest table in the schema.

---

## 3. Soft deletes

Eight tables carry `deleted_at`: `users`, `projects`, `boards`, `board_statuses`, `tasks`,
`labels`, `comments`, `attachments`.

Excluded on purpose:

| Table | Why not |
| --- | --- |
| `roles`, `priorities`, `board_status_templates` | Reference data — removed only by an admin, and `RESTRICT` already blocks removal while in use |
| `project_members` | Membership is a link; removal is recorded in `activity_logs`. A tombstone would also break `UNIQUE(project_id, user_id)` |
| `task_labels` | Un-tagging is not history worth keeping; a tombstone would defeat the composite PK |
| `activity_logs` | Append-only audit. A log row that can be hidden is not an audit row — it also has no `updated_at` |
| `password_resets` | Ephemeral; expired rows are swept |
| `refresh_tokens` | `revoked_at` *is* the soft delete, and carries revocation meaning |
| `notifications` | Dismissing is a genuine delete |

### The soft-delete + UNIQUE problem, and how it is solved

A plain `UNIQUE(email)` would let one soft-deleted account block that address forever. Adding
`deleted_at` to the key does not work either: MySQL treats `NULL`s in a unique index as distinct,
so *every* live row (`deleted_at IS NULL`) would be considered unique and duplicates would slip in.

The fix is a generated column that is `1` while alive and `NULL` once deleted:

```sql
deleted_at  TIMESTAMP NULL DEFAULT NULL,
active_flag TINYINT UNSIGNED GENERATED ALWAYS AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
UNIQUE KEY uq_users_email_active (email, active_flag)
```

Many soft-deleted rows may share an email (their `active_flag` is `NULL`, hence distinct), while
only **one** live row per email is possible. Applied to `users.email`, `projects.code`,
`boards(project_id, name)`, `board_statuses(board_id, slug)` and `labels(project_id, slug)`.

*Verified:* soft-deleting an account then re-registering that address succeeds; a second live
account with the same address fails with error 1062.

**`tasks` deliberately does not use this.** `UNIQUE(project_id, task_number)` has no `active_flag`,
because task numbers must never be reused — a soft-deleted `TT-14` must keep blocking a second
`TT-14`.

Every query against a soft-deleted table must filter `deleted_at IS NULL`; the composite indexes
(`idx_tasks_project_deleted`, `idx_comments_task_created`, …) lead with that column.

---

## 4. Cascade rules

| Rule | Count | Applied to |
| --- | --- | --- |
| `CASCADE` | 20 | Ownership: a project owns its boards, a board its statuses, a task its comments |
| `SET NULL` | 8 | Optional people: `assignee_id`, `created_by`, `invited_by`, `actor_id` |
| `RESTRICT` | 8 | Lookups and authorship: `role_id`, `priority_id`, `board_status_id`, `reporter_id` |

The principle: **CASCADE follows ownership, RESTRICT protects references, SET NULL protects
optional links.** Deleting a person must never destroy their work — `assignee_id` goes `NULL`
(the task survives, unassigned), while `reporter_id` and `comments.user_id` are `RESTRICT` so
authorship can never silently vanish.

*Verified:* deleting a task removes its subtasks, labels, comments and attachments; purging a user
nulls their assignments while the tasks survive; roles, priorities and in-use statuses cannot be
deleted.

### One caveat worth knowing

`DELETE FROM projects WHERE id = ?` **fails on its own** with error 1451. A project cascades down
two paths simultaneously — `projects → tasks` and `projects → boards → board_statuses` — and
`tasks.board_status_id` is `RESTRICT`. MySQL does not guarantee the order of parallel cascade
paths, so the RESTRICT can abort the statement.

Delete the tasks first, in one transaction:

```sql
DELETE FROM tasks    WHERE project_id = :id;   -- also clears comments, attachments, subtasks
DELETE FROM projects WHERE id = :id;           -- now cascades cleanly
```

Provided as [`maintenance/purge_project.sql`](maintenance/purge_project.sql). The `RESTRICT` is
kept because it is the right rule for the far more common operation — dropping a Kanban column that
still holds tasks must never silently destroy them. Normal application flow soft-deletes projects,
so this ordered purge is a rare admin path.

---

## 5. Indexing

94 indexes, each earning its place against a known access pattern:

| Index | Query it serves |
| --- | --- |
| `idx_tasks_board_column (board_id, board_status_id, position)` | Rendering a Kanban board in column order — the single hottest query |
| `idx_tasks_assignee_open (assignee_id, deleted_at, due_date)` | "My open tasks, soonest due" |
| `idx_tasks_project_deleted (project_id, deleted_at)` | Every project-scoped listing |
| `ft_tasks_search (title, description)` | `FULLTEXT` task search |
| `idx_notifications_inbox (user_id, read_at, created_at)` | Unread notification badge and feed, served entirely from the index |
| `idx_activity_logs_subject (subject_type, subject_id, created_at)` | "History of this task" |
| `idx_refresh_tokens_user_active (user_id, revoked_at, expires_at)` | Validating a refresh token |
| `idx_comments_task_created (task_id, deleted_at, created_at)` | A task's discussion in order |

Column order follows the equality-then-range rule: equality predicates first, then the
soft-delete filter, then whatever the result is sorted or ranged by. Every foreign key is also
indexed (InnoDB requires it) which doubles as the reverse-lookup index.

---

## 6. Security-relevant choices

- **`password_resets.token_hash` and `refresh_tokens.token_hash` store only SHA-256 hashes.** The
  raw token exists solely in the email or the client. A database leak cannot be replayed.
- **`refresh_tokens.parent_id`** chains each token to the one it replaced, so reuse of an
  already-rotated token — the classic token-theft signal — is a single lookup.
- **`refresh_tokens.jti` is `CHAR(32)`**, matching the identifier `App\Services\TokenService`
  already issues (`bin2hex(random_bytes(16))`).
- **`uuid` columns** on users, projects, tasks, attachments and notifications give public
  identifiers so sequential ids are never exposed in URLs.
- **`ip_address` is `VARBINARY(16)`** (`INET6_ATON`), correct for IPv6 and half the size of text.
- **`attachments.stored_name`** is separate from `original_name` so the on-disk filename is never
  client-controlled.

---

## 7. Application-level rules the schema cannot enforce

1. **`tasks.task_number`** — allocated by incrementing `projects.task_sequence` inside the same
   transaction as the task insert. Gives gap-free, project-local numbering (`TT-101`) without a
   global lock. `UNIQUE(project_id, task_number)` is the safety net.
2. **New boards copy their statuses** from `board_status_templates`:
   ```sql
   INSERT INTO board_statuses (board_id, name, slug, category, color, position, is_default, is_final)
   SELECT :board_id, name, slug, category, color, position, is_default, is_final
   FROM board_status_templates WHERE board_type = :type ORDER BY position;
   ```
3. **`tasks.completed_at`** is stamped when a task enters a status whose `is_final = 1`.
4. **`tasks.project_id` must match `boards.project_id`** — the denormalisation noted above.
5. **Only one `is_default` status per board**, and one default board per project.
6. **Soft-delete cascading is the application's job.** Soft-deleting a project does *not* stamp
   `deleted_at` on its tasks; queries filter through the parent, or the service stamps children
   explicitly.
7. **A `board_members` row requires the same user to already be in that board's `project_members`.**
   No foreign key can express "this row in table A must be accompanied by a matching row in table B
   scoped through a third table" — `BoardService::addMember` checks it before inserting. Removing
   someone from the project does **not** cascade to `board_members` (there is no FK between them for
   the same reason), so a stale board membership can outlive project membership; the application
   does not currently sweep this, which is a known gap for a future cleanup job.
