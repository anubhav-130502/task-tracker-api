-- Seed: permissions (reference data - required, idempotent)
--
-- The catalog, plus the default grants that reproduce today's hard-coded
-- behaviour exactly - nothing changes until an admin edits Settings >
-- Permissions. Admin is never seeded here: it is always fully granted in
-- code (see PermissionRepository::roleHasPermission), so it can't drift or
-- be accidentally revoked.
--
-- A handful of capabilities shown in the old read-only matrix aren't seeded
-- with a Manager/Employee grant here even though that matrix showed them as
-- available to a "Manager": those were describing a project-level Manager
-- (a per-project membership role), not this global role-permission system.
-- The underlying project/task-ownership rules that actually grant that access
-- are untouched by this table - these permissions are an ADDITIONAL, global
-- override layer on top of them, so granting one here reaches every project,
-- not just ones the role's members already manage.

INSERT INTO permissions (group_name, `key`, label, description, sort_order) VALUES
    ('Users', 'users.view', 'View the user directory', 'Browse and search every account.', 10),
    ('Users', 'users.manage', 'Create and edit users', 'Create accounts, edit details, activate/suspend, and reset passwords. Limited to Employee accounts unless the role is Admin.', 20),
    ('Users', 'users.delete', 'Delete users', '', 30),
    ('Projects', 'projects.create', 'Create a project', '', 10),
    ('Projects', 'projects.edit', 'Edit any project', 'In addition to a project''s own owner and project-level Manager, who can always edit it.', 20),
    ('Projects', 'projects.manage_members', 'Manage members on any project', 'In addition to a project''s own owner and project-level Manager.', 30),
    ('Projects', 'projects.delete', 'Delete any project', 'In addition to a project''s own owner, who can always delete it.', 40),
    ('Boards & Tasks', 'tasks.delete', 'Delete any task', 'In addition to a project''s own owner and project-level Manager.', 10),
    ('Boards & Tasks', 'comments.moderate', 'Edit or delete anyone''s comment', 'Everyone may edit or delete their own comment regardless of this permission.', 20),
    ('Reports', 'reports.workload', 'View the Employee Workload report', 'Shows every teammate''s workload by name.', 10),
    ('Settings', 'settings.manage_reference_data', 'Manage roles, priorities & board statuses', '', 10),
    ('Settings', 'settings.manage_app', 'Manage SMTP & application settings', '', 20)
ON DUPLICATE KEY UPDATE
    group_name  = VALUES(group_name),
    label       = VALUES(label),
    description = VALUES(description),
    sort_order  = VALUES(sort_order);

-- Default grants preserving current behaviour exactly.
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON (
    (r.slug = 'manager' AND p.`key` IN ('users.view', 'users.manage', 'projects.create', 'reports.workload'))
)
ON DUPLICATE KEY UPDATE granted_at = granted_at;
