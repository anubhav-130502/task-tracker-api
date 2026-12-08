<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Global Search's read path across five unrelated tables.
 *
 * Deliberately its own repository rather than five new methods bolted onto
 * ProjectRepository/TaskRepository/etc: every method here returns a flat,
 * search-result shape (id + title + a couple of breadcrumb fields), never a
 * domain model, because a search hit is a pointer to go look at the real
 * thing, not the thing itself.
 *
 * Two search strategies, chosen per column, not one applied everywhere:
 *   - FULLTEXT (tasks.title/description, comments.body): free text that can
 *     run to a sentence or more, where a leading-wildcard LIKE would mean a
 *     full table scan on every keystroke. tasks already shipped its index;
 *     comments gained one in 019_add_comments_fulltext_index.sql.
 *   - LIKE (projects, users, labels): short fields (a name, an email, a
 *     project code) where FULLTEXT's minimum-token-length and stopword
 *     rules would silently swallow exactly the short/common queries users
 *     type most ("Al", "QA", "bug") — matches the convention every other
 *     list endpoint already uses (see ProjectRepository::buildFilters).
 *
 * Every query is scoped FIRST by project visibility (an indexed owner_id /
 * project_members lookup identical to ProjectPolicy::visibilityScope), so
 * the expensive text match only ever runs over rows the caller may see.
 */
final class SearchRepository extends AbstractRepository
{
    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function projects(?int $visibleToUserId, string $term, int $page, int $perPage): array
    {
        [$visWhere, $visBindings] = $this->visibilityClause('p', $visibleToUserId);

        $bindings            = $visBindings;
        $bindings['search']  = $this->likeTerm($term);

        $where = "p.deleted_at IS NULL {$visWhere} AND CONCAT_WS(' ', p.name, p.code, COALESCE(p.description, '')) LIKE :search";

        $total = (int) $this->fetchColumn("SELECT COUNT(*) FROM projects p WHERE {$where}", $bindings);

        $rows = $this->fetchAll(
            sprintf(
                "SELECT p.id, p.uuid, p.code, p.name, p.description, p.color, p.status
                 FROM projects p
                 WHERE %s
                 ORDER BY p.name ASC
                 LIMIT %d OFFSET %d",
                $where,
                $perPage,
                ($page - 1) * $perPage,
            ),
            $bindings,
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'          => (int) $row['id'],
                'uuid'        => (string) $row['uuid'],
                'code'        => (string) $row['code'],
                'name'        => (string) $row['name'],
                'description' => $row['description'],
                'color'       => (string) $row['color'],
                'status'      => (string) $row['status'],
            ], $rows),
            'total' => $total,
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function tasks(?int $visibleToUserId, string $term, int $page, int $perPage): array
    {
        [$visWhere, $visBindings] = $this->visibilityClause('p', $visibleToUserId);

        $text = $this->textCondition(
            $term,
            't.title, t.description',
            "CONCAT_WS(' ', t.title, COALESCE(t.description, ''))",
            'task',
        );

        // No usable words at all (e.g. a query of just "--"): fall back to the
        // task-key comparison alone - an empty MATCH expression errors.
        $textClause = $text['sql'] !== null ? "{$text['sql']} OR " : '';

        $where = "t.deleted_at IS NULL {$visWhere}
                  AND ({$textClause}CONCAT(p.code, '-', t.task_number) LIKE :key_like)";

        // Native prepares (PDO::ATTR_EMULATE_PREPARES = false) reject a bound
        // array containing a key the query text never references — not just
        // a missing one — so each query below gets exactly the placeholders
        // it uses, not a shared superset.
        $countBindings = $visBindings + ['key_like' => $this->likeTerm($term)] + $text['bindings'];
        $relevance     = $text['boolean'] !== '' ? 'MATCH(t.title, t.description) AGAINST(:rel_bool IN BOOLEAN MODE)' : '0';
        $rowBindings   = $text['boolean'] !== '' ? $countBindings + ['rel_bool' => $text['boolean']] : $countBindings;

        $total = (int) $this->fetchColumn(
            "SELECT COUNT(*) FROM tasks t INNER JOIN projects p ON p.id = t.project_id WHERE {$where}",
            $countBindings,
        );

        $rows = $this->fetchAll(
            sprintf(
                "SELECT t.id, t.uuid, t.project_id, t.board_id, t.task_number, t.title, t.type,
                        t.due_date, t.completed_at,
                        p.code AS project_code, p.name AS project_name,
                        bs.name AS status_name, bs.color AS status_color,
                        (%s) AS relevance
                 FROM tasks t
                 INNER JOIN projects p ON p.id = t.project_id
                 INNER JOIN board_statuses bs ON bs.id = t.board_status_id
                 WHERE %s
                 ORDER BY relevance DESC, t.updated_at DESC
                 LIMIT %d OFFSET %d",
                $relevance,
                $where,
                $perPage,
                ($page - 1) * $perPage,
            ),
            $rowBindings,
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'            => (int) $row['id'],
                'uuid'          => (string) $row['uuid'],
                'project_id'    => (int) $row['project_id'],
                'board_id'      => (int) $row['board_id'],
                'task_key'      => $row['project_code'] . '-' . $row['task_number'],
                'title'         => (string) $row['title'],
                'type'          => (string) $row['type'],
                'due_date'      => $row['due_date'],
                'completed_at'  => $row['completed_at'],
                'project_code'  => (string) $row['project_code'],
                'project_name'  => (string) $row['project_name'],
                'status_name'   => (string) $row['status_name'],
                'status_color'  => (string) $row['status_color'],
            ], $rows),
            'total' => $total,
        ];
    }

    /**
     * Only ever called for an actor who may already see /users (the caller
     * enforces that — see SearchService::isUserSearchAllowed) so, unlike the
     * other four, this has no project-visibility scoping to apply.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function users(string $term, int $page, int $perPage): array
    {
        $bindings = ['search' => $this->likeTerm($term)];

        $where = "u.deleted_at IS NULL
                  AND CONCAT_WS(' ', u.first_name, u.last_name, u.email, COALESCE(u.job_title, '')) LIKE :search";

        $total = (int) $this->fetchColumn("SELECT COUNT(*) FROM users u WHERE {$where}", $bindings);

        $rows = $this->fetchAll(
            sprintf(
                "SELECT u.id, u.uuid, u.first_name, u.last_name, u.email, u.job_title, u.status,
                        r.name AS role_name, r.slug AS role_slug
                 FROM users u
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE %s
                 ORDER BY u.first_name ASC, u.last_name ASC
                 LIMIT %d OFFSET %d",
                $where,
                $perPage,
                ($page - 1) * $perPage,
            ),
            $bindings,
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'uuid'       => (string) $row['uuid'],
                'first_name' => (string) $row['first_name'],
                'last_name'  => (string) $row['last_name'],
                'full_name'  => trim($row['first_name'] . ' ' . $row['last_name']),
                'email'      => (string) $row['email'],
                'job_title'  => $row['job_title'],
                'status'     => (string) $row['status'],
                'role_name'  => (string) $row['role_name'],
                'role_slug'  => (string) $row['role_slug'],
            ], $rows),
            'total' => $total,
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function comments(?int $visibleToUserId, string $term, int $page, int $perPage): array
    {
        [$visWhere, $visBindings] = $this->visibilityClause('p', $visibleToUserId);

        $text = $this->textCondition($term, 'c.body', 'c.body', 'comment');

        // No usable words (see tasks() above) can never match — a comment
        // search always requires actual text to look for.
        if ($text['sql'] === null) {
            return ['items' => [], 'total' => 0];
        }

        $where = "c.deleted_at IS NULL AND t.deleted_at IS NULL {$visWhere}
                  AND {$text['sql']}";

        // See tasks(): native prepares reject bound keys the query text
        // doesn't reference, so only the row query gets :rel_bool.
        $countBindings = $visBindings + $text['bindings'];
        $relevance     = $text['boolean'] !== '' ? 'MATCH(c.body) AGAINST(:rel_bool IN BOOLEAN MODE)' : '0';
        $rowBindings   = $text['boolean'] !== '' ? $countBindings + ['rel_bool' => $text['boolean']] : $countBindings;

        $total = (int) $this->fetchColumn(
            "SELECT COUNT(*)
             FROM comments c
             INNER JOIN tasks t ON t.id = c.task_id
             INNER JOIN projects p ON p.id = t.project_id
             WHERE {$where}",
            $countBindings,
        );

        $rows = $this->fetchAll(
            sprintf(
                "SELECT c.id, c.task_id, c.body, c.created_at,
                        t.task_number, t.title AS task_title, t.board_id,
                        p.id AS project_id, p.code AS project_code, p.name AS project_name,
                        u.uuid AS author_uuid, u.first_name AS author_first_name, u.last_name AS author_last_name,
                        (%s) AS relevance
                 FROM comments c
                 INNER JOIN tasks t ON t.id = c.task_id
                 INNER JOIN projects p ON p.id = t.project_id
                 INNER JOIN users u ON u.id = c.user_id
                 WHERE %s
                 ORDER BY relevance DESC, c.created_at DESC
                 LIMIT %d OFFSET %d",
                $relevance,
                $where,
                $perPage,
                ($page - 1) * $perPage,
            ),
            $rowBindings,
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'           => (int) $row['id'],
                'task_id'      => (int) $row['task_id'],
                'task_key'     => $row['project_code'] . '-' . $row['task_number'],
                'task_title'   => (string) $row['task_title'],
                'board_id'     => (int) $row['board_id'],
                'project_id'   => (int) $row['project_id'],
                'project_code' => (string) $row['project_code'],
                'project_name' => (string) $row['project_name'],
                'snippet'      => self::snippet((string) $row['body'], $term),
                'author_name'  => trim(($row['author_first_name'] ?? '') . ' ' . ($row['author_last_name'] ?? '')),
                'created_at'   => $row['created_at'],
            ], $rows),
            'total' => $total,
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function labels(?int $visibleToUserId, string $term, int $page, int $perPage): array
    {
        [$visWhere, $visBindings] = $this->visibilityClause('p', $visibleToUserId);

        $bindings           = $visBindings;
        $bindings['search'] = $this->likeTerm($term);

        $where = "l.deleted_at IS NULL {$visWhere}
                  AND CONCAT_WS(' ', l.name, COALESCE(l.description, '')) LIKE :search";

        $total = (int) $this->fetchColumn(
            "SELECT COUNT(*) FROM labels l INNER JOIN projects p ON p.id = l.project_id WHERE {$where}",
            $bindings,
        );

        $rows = $this->fetchAll(
            sprintf(
                "SELECT l.id, l.name, l.color, l.description,
                        p.id AS project_id, p.code AS project_code, p.name AS project_name
                 FROM labels l
                 INNER JOIN projects p ON p.id = l.project_id
                 WHERE %s
                 ORDER BY l.name ASC
                 LIMIT %d OFFSET %d",
                $where,
                $perPage,
                ($page - 1) * $perPage,
            ),
            $bindings,
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'           => (int) $row['id'],
                'name'         => (string) $row['name'],
                'color'        => (string) $row['color'],
                'description'  => $row['description'],
                'project_id'   => (int) $row['project_id'],
                'project_code' => (string) $row['project_code'],
                'project_name' => (string) $row['project_name'],
            ], $rows),
            'total' => $total,
        ];
    }

    // ------------------------------------------------------------- helpers

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function visibilityClause(string $projectAlias, ?int $visibleToUserId): array
    {
        if ($visibleToUserId === null) {
            return ['', []];
        }

        return [
            " AND ({$projectAlias}.owner_id = :vis_owner OR EXISTS (
                SELECT 1 FROM project_members pm
                WHERE pm.project_id = {$projectAlias}.id AND pm.user_id = :vis_member
            ))",
            ['vis_owner' => $visibleToUserId, 'vis_member' => $visibleToUserId],
        ];
    }

    /**
     * InnoDB's built-in FULLTEXT stopword list (INFORMATION_SCHEMA.
     * INNODB_FT_DEFAULT_STOPWORD). These words are never indexed, so a
     * required "+the*" can never match anything.
     */
    private const FT_STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i',
        'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when',
        'where', 'who', 'will', 'with', 'und', 'www',
    ];

    /** innodb_ft_min_token_size's default: shorter words are not indexed either. */
    private const FT_MIN_WORD_LENGTH = 3;

    /**
     * The text-matching condition for a search term over $columns.
     *
     * Every word is required (AND - a multi-word search narrows, it doesn't
     * broaden), each a prefix match so "complet" already finds "completed".
     * FULLTEXT operators in the raw query (+-*"()~<>@) are stripped first so
     * user input can never break the MATCH syntax or turn "narrow" into
     * "broaden" (a bare `-word` would exclude it). Words FULLTEXT can find go into one
     * MATCH ... AGAINST; words it never indexes - shorter than 3 characters
     * ("QA", "UI", "v2") or stopwords ("to", "it") - are matched with LIKE
     * instead. Previously those were sent to MATCH as required terms too,
     * which can never be satisfied, so a search for "QA" or "to do" returned
     * nothing at all.
     *
     * @param string $matchColumns The FULLTEXT index's columns, e.g. "t.title, t.description".
     * @param string $likeExpr     What to LIKE short words against, e.g. "CONCAT_WS(' ', t.title, ...)".
     * @param string $prefix       Placeholder prefix, unique per query.
     *
     * @return array{sql: ?string, bindings: array<string, string>, boolean: string}
     *         sql is null when the term has no usable words at all.
     */
    private function textCondition(string $term, string $matchColumns, string $likeExpr, string $prefix): array
    {
        $clean = preg_replace('/[+\-<>()~*"@]+/', ' ', $term) ?? '';
        $words = array_values(array_filter(preg_split('/\s+/', trim($clean)) ?: [], static fn (string $w): bool => $w !== ''));

        $indexed  = [];
        $parts    = [];
        $bindings = [];

        foreach ($words as $i => $word) {
            if (mb_strlen($word) >= self::FT_MIN_WORD_LENGTH && !in_array(mb_strtolower($word), self::FT_STOPWORDS, true)) {
                $indexed[] = '+' . $word . '*';

                continue;
            }

            $key            = "{$prefix}_like{$i}";
            $parts[]        = "{$likeExpr} LIKE :{$key}";
            $bindings[$key] = '%' . addcslashes($word, '%_\\') . '%';
        }

        $boolean = implode(' ', $indexed);

        if ($boolean !== '') {
            array_unshift($parts, "MATCH({$matchColumns}) AGAINST(:{$prefix}_bool IN BOOLEAN MODE)");
            $bindings["{$prefix}_bool"] = $boolean;
        }

        return [
            'sql'      => $parts === [] ? null : '(' . implode(' AND ', $parts) . ')',
            'bindings' => $bindings,
            'boolean'  => $boolean,
        ];
    }

    private function likeTerm(string $term): string
    {
        return '%' . addcslashes(trim($term), '%_\\') . '%';
    }

    /**
     * A short excerpt around the first hit of $term in $body, so a comment
     * result reads as "...the context around your match..." instead of
     * dumping a whole paragraph into a search results row.
     */
    private static function snippet(string $body, string $term, int $radius = 60): string
    {
        $plain = trim(preg_replace('/\s+/', ' ', $body) ?? $body);

        $firstWord = preg_split('/\s+/', trim($term))[0] ?? '';
        $pos       = $firstWord === '' ? false : mb_stripos($plain, $firstWord);

        if ($pos === false) {
            return mb_strlen($plain) > $radius * 2
                ? mb_substr($plain, 0, $radius * 2) . '…'
                : $plain;
        }

        $start   = max(0, $pos - $radius);
        $excerpt = mb_substr($plain, $start, $radius * 2);

        return ($start > 0 ? '…' : '') . $excerpt . (($start + $radius * 2) < mb_strlen($plain) ? '…' : '');
    }
}
