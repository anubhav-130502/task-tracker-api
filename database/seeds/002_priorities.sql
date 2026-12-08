-- Seed: priorities (reference data - required, idempotent)
--
-- `level` drives sorting so "order by urgency" never depends on the label text.
-- Medium is flagged is_default and is what tasks.priority_id falls back to when
-- the client omits a priority.

-- The upsert below reserves a new AUTO_INCREMENT value for every row it
-- tries, even rows that already exist and are only updated, so each re-run
-- used to push the TINYINT id counter further until it hit 255 and the seed
-- failed ("Out of range value for column 'id'"). This pulls the counter back
-- to MAX(id) + 1 first; existing ids are untouched.
ALTER TABLE priorities AUTO_INCREMENT = 1;

INSERT INTO priorities (name, slug, level, color, icon, is_default) VALUES
    ('Lowest',  'lowest',  1, '#94A3B8', 'chevron-double-down', 0),
    ('Low',     'low',     2, '#38BDF8', 'chevron-down',        0),
    ('Medium',  'medium',  3, '#F59E0B', 'equals',              1),
    ('High',    'high',    4, '#F97316', 'chevron-up',          0),
    ('Highest', 'highest', 5, '#EF4444', 'chevron-double-up',   0)
ON DUPLICATE KEY UPDATE
    level      = VALUES(level),
    color      = VALUES(color),
    icon       = VALUES(icon),
    is_default = VALUES(is_default);
