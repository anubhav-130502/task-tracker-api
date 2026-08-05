-- Migration: add_comments_fulltext_index
--
-- Global Search needs to search comment bodies efficiently. Comments have no
-- search support at all today, and a body can run to a paragraph, so a LIKE
-- '%term%' scan (the pattern used for the short fields on projects/users/
-- labels) would mean reading every live comment on every keystroke. tasks
-- already ships a FULLTEXT index for exactly this reason (see
-- 011_create_tasks_table.sql) — this gives comments the same treatment.

-- @UP
ALTER TABLE comments ADD FULLTEXT KEY ft_comments_search (body);

-- @DOWN
ALTER TABLE comments DROP INDEX ft_comments_search;
