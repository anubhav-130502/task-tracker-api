-- Seed: default board statuses (reference data - required, idempotent)
--
-- The six defaults every new Kanban board starts with. board_statuses rows are
-- per board, so the application COPIES these on board creation:
--
--   INSERT INTO board_statuses
--       (board_id, name, slug, category, color, position, is_default, is_final)
--   SELECT :board_id, name, slug, category, color, position, is_default, is_final
--   FROM board_status_templates
--   WHERE board_type = :type
--   ORDER BY position;
--
-- `category` maps the six names onto the three semantics reporting needs, so a
-- team that renames "Testing" to "QA" keeps working burndown charts.

INSERT INTO board_status_templates (name, slug, category, color, position, is_default, is_final, board_type) VALUES
    ('Backlog',     'backlog',     'todo',        '#94A3B8', 1, 0, 0, 'kanban'),
    ('Todo',        'todo',        'todo',        '#3B82F6', 2, 1, 0, 'kanban'),
    ('In Progress', 'in-progress', 'in_progress', '#F59E0B', 3, 0, 0, 'kanban'),
    ('Review',      'review',      'in_progress', '#8B5CF6', 4, 0, 0, 'kanban'),
    ('Testing',     'testing',     'in_progress', '#06B6D4', 5, 0, 0, 'kanban'),
    ('Done',        'done',        'done',        '#10B981', 6, 0, 1, 'kanban')
ON DUPLICATE KEY UPDATE
    name       = VALUES(name),
    category   = VALUES(category),
    color      = VALUES(color),
    position   = VALUES(position),
    is_default = VALUES(is_default),
    is_final   = VALUES(is_final);
