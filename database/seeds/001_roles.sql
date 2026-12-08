-- Seed: roles (reference data - required, idempotent)
--
-- `level` expresses privilege rank so authorisation checks compare numbers
-- instead of hard-coding role names: a Manager (50) outranks an Employee (10).
--
-- These same rows are reused by project_members.role_id to describe a user's
-- role inside one project, so someone can be a global Employee and still be the
-- Manager of a single project.

-- The upsert below reserves a new AUTO_INCREMENT value for every row it
-- tries, even rows that already exist and are only updated, so each re-run
-- used to push the TINYINT id counter further until it hit 255 and the seed
-- failed ("Out of range value for column 'id'"). This pulls the counter back
-- to MAX(id) + 1 first; existing ids are untouched.
ALTER TABLE roles AUTO_INCREMENT = 1;

INSERT INTO roles (name, slug, description, level, is_system) VALUES
    ('Admin',    'admin',    'Full system access: manages users, roles and every project.', 100, 1),
    ('Manager',  'manager',  'Creates and runs projects, manages members, boards and tasks.', 50, 1),
    ('Employee', 'employee', 'Works on assigned tasks and comments within their projects.',   10, 1)
ON DUPLICATE KEY UPDATE
    description = VALUES(description),
    level       = VALUES(level),
    is_system   = VALUES(is_system);
