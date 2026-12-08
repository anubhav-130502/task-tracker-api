-- Seed: demo workspace (OPTIONAL - sample data, safe to skip in production)
--
-- Run only this file with:  php bin/migrate.php seed --file=004_demo_workspace
-- Skip it by deleting the file, or by seeding the reference files individually.
--
-- Every statement is re-runnable: rows are matched on their natural unique keys
-- (email, project code, task number, label slug) rather than blindly inserted.
--
-- All three demo accounts share the password:  Password123!

-- ---------------------------------------------------------------------------
-- Users
-- ---------------------------------------------------------------------------
INSERT INTO users (uuid, role_id, first_name, last_name, email, email_verified_at, password_hash, job_title, timezone, status)
SELECT UUID(), r.id, 'Ada', 'Sterling', 'admin@tasktracker.test', NOW(),
       '$2y$10$qRI9OiTufJS5fn76UpcvbOwFPVUDDTm56Au/hci5WchWEabwBm/W2',
       'Platform Administrator', 'UTC', 'active'
FROM roles r WHERE r.slug = 'admin'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), job_title = VALUES(job_title);

INSERT INTO users (uuid, role_id, first_name, last_name, email, email_verified_at, password_hash, job_title, timezone, status)
SELECT UUID(), r.id, 'Marcus', 'Reyes', 'manager@tasktracker.test', NOW(),
       '$2y$10$qRI9OiTufJS5fn76UpcvbOwFPVUDDTm56Au/hci5WchWEabwBm/W2',
       'Delivery Manager', 'UTC', 'active'
FROM roles r WHERE r.slug = 'manager'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), job_title = VALUES(job_title);

INSERT INTO users (uuid, role_id, first_name, last_name, email, email_verified_at, password_hash, job_title, timezone, status)
SELECT UUID(), r.id, 'Priya', 'Nair', 'employee@tasktracker.test', NOW(),
       '$2y$10$qRI9OiTufJS5fn76UpcvbOwFPVUDDTm56Au/hci5WchWEabwBm/W2',
       'Software Engineer', 'UTC', 'active'
FROM roles r WHERE r.slug = 'employee'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), job_title = VALUES(job_title);

SET @admin_id    = (SELECT id FROM users WHERE email = 'admin@tasktracker.test');
SET @manager_id  = (SELECT id FROM users WHERE email = 'manager@tasktracker.test');
SET @employee_id = (SELECT id FROM users WHERE email = 'employee@tasktracker.test');

-- ---------------------------------------------------------------------------
-- Project
-- ---------------------------------------------------------------------------
INSERT INTO projects (uuid, owner_id, code, name, description, color, status, is_private, start_date, due_date, task_sequence)
VALUES (UUID(), @manager_id, 'TT', 'Task Tracker Platform',
        'Internal delivery project tracking the team''s work on the Task Tracker product.',
        '#2563EB', 'active', 1, CURRENT_DATE, DATE_ADD(CURRENT_DATE, INTERVAL 90 DAY), 4)
ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), owner_id = VALUES(owner_id);

SET @project_id = (SELECT id FROM projects WHERE code = 'TT' AND deleted_at IS NULL);

-- ---------------------------------------------------------------------------
-- Membership: manager runs the project, employee works in it, admin observes
-- ---------------------------------------------------------------------------
INSERT INTO project_members (project_id, user_id, role_id, invited_by)
SELECT @project_id, @manager_id, r.id, @admin_id FROM roles r WHERE r.slug = 'manager'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO project_members (project_id, user_id, role_id, invited_by)
SELECT @project_id, @employee_id, r.id, @manager_id FROM roles r WHERE r.slug = 'employee'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO project_members (project_id, user_id, role_id, invited_by)
SELECT @project_id, @admin_id, r.id, @admin_id FROM roles r WHERE r.slug = 'admin'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

-- ---------------------------------------------------------------------------
-- Board
-- ---------------------------------------------------------------------------
INSERT INTO boards (project_id, name, description, type, position, is_default, created_by)
VALUES (@project_id, 'Delivery Board', 'Primary Kanban board for the platform team.', 'kanban', 1, 1, @manager_id)
ON DUPLICATE KEY UPDATE description = VALUES(description), is_default = VALUES(is_default);

SET @board_id = (SELECT id FROM boards WHERE project_id = @project_id AND name = 'Delivery Board' AND deleted_at IS NULL);

-- Instantiate the six default statuses from the template table. This is exactly
-- the query the application runs whenever a board is created.
INSERT INTO board_statuses (board_id, name, slug, category, color, position, is_default, is_final)
SELECT @board_id, t.name, t.slug, t.category, t.color, t.position, t.is_default, t.is_final
FROM board_status_templates t
WHERE t.board_type = 'kanban'
ORDER BY t.position
ON DUPLICATE KEY UPDATE
    name     = VALUES(name),
    category = VALUES(category),
    color    = VALUES(color),
    position = VALUES(position);

SET @st_backlog = (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'backlog'     AND deleted_at IS NULL);
SET @st_todo    = (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'todo'        AND deleted_at IS NULL);
SET @st_progress= (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'in-progress' AND deleted_at IS NULL);
SET @st_review  = (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'review'      AND deleted_at IS NULL);
SET @st_done    = (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'done'        AND deleted_at IS NULL);

-- ---------------------------------------------------------------------------
-- Labels
-- ---------------------------------------------------------------------------
INSERT INTO labels (project_id, name, slug, color, description, created_by) VALUES
    (@project_id, 'bug',           'bug',           '#EF4444', 'Something is broken.',            @manager_id),
    (@project_id, 'feature',       'feature',       '#10B981', 'New capability.',                 @manager_id),
    (@project_id, 'documentation', 'documentation', '#6366F1', 'Docs and developer experience.',  @manager_id),
    (@project_id, 'urgent',        'urgent',        '#F97316', 'Needs attention this sprint.',    @manager_id)
ON DUPLICATE KEY UPDATE color = VALUES(color), description = VALUES(description);

SET @lbl_bug     = (SELECT id FROM labels WHERE project_id = @project_id AND slug = 'bug'           AND deleted_at IS NULL);
SET @lbl_feature = (SELECT id FROM labels WHERE project_id = @project_id AND slug = 'feature'       AND deleted_at IS NULL);
SET @lbl_docs    = (SELECT id FROM labels WHERE project_id = @project_id AND slug = 'documentation' AND deleted_at IS NULL);
SET @lbl_urgent  = (SELECT id FROM labels WHERE project_id = @project_id AND slug = 'urgent'        AND deleted_at IS NULL);

SET @prio_medium  = (SELECT id FROM priorities WHERE slug = 'medium');
SET @prio_high    = (SELECT id FROM priorities WHERE slug = 'high');
SET @prio_highest = (SELECT id FROM priorities WHERE slug = 'highest');
SET @prio_low     = (SELECT id FROM priorities WHERE slug = 'low');

-- ---------------------------------------------------------------------------
-- Tasks
-- ---------------------------------------------------------------------------
INSERT INTO tasks (uuid, project_id, board_id, board_status_id, priority_id, reporter_id, assignee_id,
                   task_number, title, description, type, position, estimate_minutes, spent_minutes, due_date, completed_at, resolution)
VALUES
    (UUID(), @project_id, @board_id, @st_done,     @prio_high,    @manager_id, @employee_id, 1,
     'Set up the Slim 4 API foundation',
     'Bootstrap the backend: DI container, middleware pipeline, error handling and the JSON envelope.',
     'task', 1, 480, 450, DATE_SUB(CURRENT_DATE, INTERVAL 2 DAY), NOW(), 'done'),

    (UUID(), @project_id, @board_id, @st_progress, @prio_highest, @manager_id, @employee_id, 2,
     'Design and migrate the database schema',
     'Normalised MySQL schema with foreign keys, indexes, cascades and soft deletes.',
     'task', 1, 600, 240, DATE_ADD(CURRENT_DATE, INTERVAL 3 DAY), NULL, NULL),

    (UUID(), @project_id, @board_id, @st_todo,     @prio_high,    @manager_id, NULL, 3,
     'Implement JWT authentication endpoints',
     'Register, login, refresh with rotation, logout and the authenticated profile endpoint.',
     'story', 1, 720, 0, DATE_ADD(CURRENT_DATE, INTERVAL 10 DAY), NULL, NULL),

    (UUID(), @project_id, @board_id, @st_backlog,  @prio_low,     @employee_id, NULL, 4,
     'Write API reference documentation',
     'Document every endpoint, the response envelope and the error codes.',
     'task', 1, 240, 0, NULL, NULL, NULL)
ON DUPLICATE KEY UPDATE
    title           = VALUES(title),
    description     = VALUES(description),
    board_status_id = VALUES(board_status_id),
    priority_id     = VALUES(priority_id),
    assignee_id     = VALUES(assignee_id);

SET @task1 = (SELECT id FROM tasks WHERE project_id = @project_id AND task_number = 1);
SET @task2 = (SELECT id FROM tasks WHERE project_id = @project_id AND task_number = 2);
SET @task3 = (SELECT id FROM tasks WHERE project_id = @project_id AND task_number = 3);
SET @task4 = (SELECT id FROM tasks WHERE project_id = @project_id AND task_number = 4);

-- A subtask, demonstrating the tasks self reference.
INSERT INTO tasks (uuid, project_id, board_id, board_status_id, priority_id, parent_task_id, reporter_id, assignee_id,
                   task_number, title, description, type, position, estimate_minutes)
VALUES (UUID(), @project_id, @board_id, @st_review, @prio_medium, @task2, @manager_id, @employee_id, 5,
        'Add seed data for roles, priorities and statuses',
        'Reference seeds plus an optional demo workspace.', 'task', 1, 120)
ON DUPLICATE KEY UPDATE title = VALUES(title), parent_task_id = VALUES(parent_task_id);

UPDATE projects SET task_sequence = 5 WHERE id = @project_id;

-- ---------------------------------------------------------------------------
-- Task labels (many-to-many)
-- ---------------------------------------------------------------------------
INSERT INTO task_labels (task_id, label_id, assigned_by) VALUES
    (@task1, @lbl_feature, @manager_id),
    (@task2, @lbl_feature, @manager_id),
    (@task2, @lbl_urgent,  @manager_id),
    (@task3, @lbl_feature, @manager_id),
    (@task3, @lbl_urgent,  @manager_id),
    (@task4, @lbl_docs,    @employee_id)
ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by);

-- ---------------------------------------------------------------------------
-- Comments (threaded: one reply to the first comment)
-- ---------------------------------------------------------------------------
INSERT INTO comments (task_id, user_id, body)
SELECT @task2, @manager_id, 'Please make sure every foreign key has an explicit ON DELETE rule.'
WHERE NOT EXISTS (SELECT 1 FROM comments WHERE task_id = @task2 AND user_id = @manager_id AND parent_comment_id IS NULL);

SET @comment1 = (SELECT id FROM comments WHERE task_id = @task2 AND parent_comment_id IS NULL ORDER BY id LIMIT 1);

INSERT INTO comments (task_id, user_id, parent_comment_id, body)
SELECT @task2, @employee_id, @comment1, 'Done. Cascades on ownership, RESTRICT on lookups, SET NULL on optional people.'
WHERE NOT EXISTS (SELECT 1 FROM comments WHERE parent_comment_id = @comment1);

-- ---------------------------------------------------------------------------
-- Activity log (append-only audit trail)
-- ---------------------------------------------------------------------------
INSERT INTO activity_logs (user_id, project_id, subject_type, subject_id, action, description, changes, ip_address)
SELECT @employee_id, @project_id, 'task', @task1, 'status_changed',
       'Ada moved TT-1 from Review to Done',
       JSON_OBJECT('before', JSON_OBJECT('status', 'Review'), 'after', JSON_OBJECT('status', 'Done')),
       INET6_ATON('127.0.0.1')
WHERE NOT EXISTS (
    SELECT 1 FROM activity_logs WHERE subject_type = 'task' AND subject_id = @task1 AND action = 'status_changed'
);

INSERT INTO activity_logs (user_id, project_id, subject_type, subject_id, action, description, ip_address)
SELECT @manager_id, @project_id, 'project', @project_id, 'created',
       'Marcus created the Task Tracker Platform project', INET6_ATON('127.0.0.1')
WHERE NOT EXISTS (
    SELECT 1 FROM activity_logs WHERE subject_type = 'project' AND subject_id = @project_id AND action = 'created'
);

-- ---------------------------------------------------------------------------
-- Notifications
-- ---------------------------------------------------------------------------
INSERT INTO notifications (uuid, user_id, actor_id, project_id, task_id, type, title, body, data, channel)
SELECT UUID(), @employee_id, @manager_id, @project_id, @task2, 'task.assigned',
       'You were assigned TT-2', 'Design and migrate the database schema',
       JSON_OBJECT('task_number', 2, 'project_code', 'TT'), 'in_app'
WHERE NOT EXISTS (
    SELECT 1 FROM notifications WHERE user_id = @employee_id AND task_id = @task2 AND type = 'task.assigned'
);

INSERT INTO notifications (uuid, user_id, actor_id, project_id, task_id, type, title, body, channel, read_at)
SELECT UUID(), @manager_id, @employee_id, @project_id, @task1, 'task.completed',
       'TT-1 was completed', 'Set up the Slim 4 API foundation', 'in_app', NOW()
WHERE NOT EXISTS (
    SELECT 1 FROM notifications WHERE user_id = @manager_id AND task_id = @task1 AND type = 'task.completed'
);
