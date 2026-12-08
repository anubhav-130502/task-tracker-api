-- Seed: default board statuses (reference data - required, idempotent)
--
-- The starter columns every new board gets, one set per board_type (kanban,
-- scrum, list - see the board_type ENUM in 009_create_board_status_templates_table.sql).
-- board_statuses rows are per board, so the application COPIES the set matching
-- a board's type on creation:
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

-- The upsert below reserves a new AUTO_INCREMENT value for every row it
-- tries, even rows that already exist and are only updated, so each re-run
-- used to push the TINYINT id counter further until it hit 255 and the seed
-- failed ("Out of range value for column 'id'"). This pulls the counter back
-- to MAX(id) + 1 first; existing ids are untouched.
ALTER TABLE board_status_templates AUTO_INCREMENT = 1;

INSERT INTO board_status_templates (name, slug, category, color, position, is_default, is_final, board_type) VALUES
    ('Backlog',     'backlog',     'todo',        '#94A3B8', 1, 0, 0, 'kanban'),
    ('Todo',        'todo',        'todo',        '#3B82F6', 2, 1, 0, 'kanban'),
    ('In Progress', 'in-progress', 'in_progress', '#F59E0B', 3, 0, 0, 'kanban'),
    ('Review',      'review',      'in_progress', '#8B5CF6', 4, 0, 0, 'kanban'),
    ('Testing',     'testing',     'in_progress', '#06B6D4', 5, 0, 0, 'kanban'),
    ('Done',        'done',        'done',        '#10B981', 6, 0, 1, 'kanban'),

    ('Product Backlog', 'product-backlog', 'todo',        '#94A3B8', 1, 1, 0, 'scrum'),
    ('Sprint Backlog',  'sprint-backlog',  'todo',        '#3B82F6', 2, 0, 0, 'scrum'),
    ('In Progress',     'in-progress',     'in_progress', '#F59E0B', 3, 0, 0, 'scrum'),
    ('Review',          'review',          'in_progress', '#8B5CF6', 4, 0, 0, 'scrum'),
    ('Done',            'done',            'done',        '#10B981', 5, 0, 1, 'scrum'),

    ('To Do',       'todo',        'todo',        '#3B82F6', 1, 1, 0, 'list'),
    ('In Progress', 'in-progress', 'in_progress', '#F59E0B', 2, 0, 0, 'list'),
    ('Done',        'done',        'done',        '#10B981', 3, 0, 1, 'list')
ON DUPLICATE KEY UPDATE
    name       = VALUES(name),
    category   = VALUES(category),
    color      = VALUES(color),
    position   = VALUES(position),
    is_default = VALUES(is_default),
    is_final   = VALUES(is_final);
