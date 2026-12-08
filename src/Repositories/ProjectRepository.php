<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Project;

final class ProjectRepository extends AbstractRepository
{
    /**
     * Counts come from correlated subqueries rather than GROUP BY joins, which
     * would multiply rows once two of them are involved.
     */
    private const SELECT = "
        SELECT p.id, p.uuid, p.owner_id, p.code, p.name, p.description, p.color,
               p.status, p.is_private, p.start_date, p.due_date, p.task_sequence,
               p.created_at, p.updated_at, p.deleted_at,
               o.uuid AS owner_uuid, o.first_name AS owner_first_name,
               o.last_name AS owner_last_name, o.email AS owner_email,
               (SELECT COUNT(*) FROM project_members pm WHERE pm.project_id = p.id) AS member_count,
               (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.deleted_at IS NULL) AS task_count
        FROM projects p
        INNER JOIN users o ON o.id = p.owner_id
    ";

    /** ORDER BY is never built from raw input — only through this map. */
    private const SORTABLE = [
        'name'       => 'p.name',
        'code'       => 'p.code',
        'status'     => 'p.status',
        'due_date'   => 'p.due_date',
        'created_at' => 'p.created_at',
        'updated_at' => 'p.updated_at',
        'owner'      => 'o.first_name',
    ];

    /**
     * @param array<string, mixed> $filters search, status, owner_id, archived
     * @param int|null             $visibleToUserId When set, only projects this
     *                                              user owns or is a member of.
     *
     * @return array{items: list<Project>, total: int}
     */
    public function paginate(
        array $filters,
        int $page,
        int $perPage,
        string $sort,
        string $direction,
        ?int $visibleToUserId = null,
    ): array {
        [$where, $bindings] = $this->buildFilters($filters, $visibleToUserId);

        $total = (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM projects p INNER JOIN users o ON o.id = p.owner_id ' . $where,
            $bindings,
        );

        $column    = self::SORTABLE[$sort] ?? 'p.created_at';
        $ascending = strtolower($direction) === 'asc';

        $sql = sprintf(
            '%s %s ORDER BY %s %s, p.id %s LIMIT %d OFFSET %d',
            self::SELECT,
            $where,
            $column,
            $ascending ? 'ASC' : 'DESC',
            $ascending ? 'ASC' : 'DESC',
            $perPage,
            ($page - 1) * $perPage,
        );

        return [
            'items' => array_map(
                static fn (array $row): Project => Project::fromArray($row),
                $this->fetchAll($sql, $bindings),
            ),
            'total' => $total,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildFilters(array $filters, ?int $visibleToUserId): array
    {
        $clauses  = ['p.deleted_at IS NULL'];
        $bindings = [];

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            // One placeholder: native prepares reject a repeated named parameter.
            $clauses[]          = "CONCAT_WS(' ', p.name, p.code, COALESCE(p.description, '')) LIKE :search";
            $bindings['search'] = '%' . addcslashes($search, '%_\\') . '%';
        }

        if (!empty($filters['status'])) {
            $clauses[]          = 'p.status = :status';
            $bindings['status'] = (string) $filters['status'];
        }

        if (!empty($filters['owner_id'])) {
            $clauses[]            = 'p.owner_id = :owner_id';
            $bindings['owner_id'] = (int) $filters['owner_id'];
        }

        // Archived projects are hidden unless asked for, so the default list is
        // the work actually in flight.
        if (!array_key_exists('archived', $filters) || $filters['archived'] === null) {
            $clauses[] = "p.status <> 'archived'";
        } elseif (filter_var($filters['archived'], FILTER_VALIDATE_BOOLEAN)) {
            $clauses[] = "p.status = 'archived'";
        }

        if ($visibleToUserId !== null) {
            // Two distinct placeholders for the same value: a named parameter
            // may not appear twice under native prepared statements.
            $clauses[]                 = '(p.owner_id = :viewer_owner OR EXISTS (
                SELECT 1 FROM project_members pm2
                WHERE pm2.project_id = p.id AND pm2.user_id = :viewer_member
            ))';
            $bindings['viewer_owner']  = $visibleToUserId;
            $bindings['viewer_member'] = $visibleToUserId;
        }

        return ['WHERE ' . implode(' AND ', $clauses), $bindings];
    }

    public function findById(int $id): ?Project
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE p.id = :id AND p.deleted_at IS NULL LIMIT 1', ['id' => $id]);

        return $row === null ? null : Project::fromArray($row);
    }

    public function findByCode(string $code): ?Project
    {
        $row = $this->fetchOne(
            self::SELECT . ' WHERE p.code = :code AND p.deleted_at IS NULL LIMIT 1',
            ['code' => $code],
        );

        return $row === null ? null : Project::fromArray($row);
    }

    public function codeTaken(string $code, ?int $exceptId = null): bool
    {
        $sql      = 'SELECT 1 FROM projects WHERE code = :code AND deleted_at IS NULL';
        $bindings = ['code' => $code];

        if ($exceptId !== null) {
            $sql .= ' AND id <> :id';
            $bindings['id'] = $exceptId;
        }

        return (bool) $this->fetchColumn($sql . ' LIMIT 1', $bindings);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): int
    {
        return $this->insert('projects', $attributes);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function update(int $id, array $attributes): void
    {
        if ($attributes === []) {
            return;
        }

        $assignments = implode(
            ', ',
            array_map(static fn (string $c): string => sprintf('%s = :%s', $c, $c), array_keys($attributes)),
        );

        $this->execute(
            sprintf('UPDATE projects SET %s WHERE id = :id', $assignments),
            $attributes + ['id' => $id],
        );
    }

    public function updateStatus(int $id, string $status): void
    {
        $this->execute('UPDATE projects SET status = :status WHERE id = :id', ['status' => $status, 'id' => $id]);
    }

    public function softDelete(int $id, ?string $deletedAt = null): void
    {
        $this->execute(
            'UPDATE projects SET deleted_at = COALESCE(:at, NOW()) WHERE id = :id AND deleted_at IS NULL',
            ['at' => $deletedAt, 'id' => $id],
        );
    }

    /**
     * Whether a user owns, or is a member of, a project.
     */
    public function isMemberOrOwner(int $projectId, int $userId): bool
    {
        return (bool) $this->fetchColumn(
            'SELECT 1 FROM projects p
             WHERE p.id = :project
               AND (p.owner_id = :user OR EXISTS (
                    SELECT 1 FROM project_members pm WHERE pm.project_id = p.id AND pm.user_id = :user2
               ))
             LIMIT 1',
            ['project' => $projectId, 'user' => $userId, 'user2' => $userId],
        );
    }
}
