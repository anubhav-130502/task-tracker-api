<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\User;

/**
 * Reads and writes the `users` table.
 *
 * Every lookup filters `deleted_at IS NULL` so a soft-deleted account is
 * invisible to authentication, and joins `roles` so callers always get a fully
 * populated User with its role attached.
 */
final class UserRepository extends AbstractRepository
{
    private const SELECT = '
        SELECT u.id, u.uuid, u.role_id, u.first_name, u.last_name, u.email,
               u.email_verified_at, u.password_hash, u.token_version, u.avatar_path, u.job_title,
               u.timezone, u.status, u.last_login_at, u.created_at, u.updated_at, u.deleted_at,
               r.name AS role_name, r.slug AS role_slug, r.level AS role_level, r.description AS role_description
        FROM users u
        INNER JOIN roles r ON r.id = u.role_id
    ';

    public function findByEmail(string $email): ?User
    {
        $row = $this->fetchOne(
            self::SELECT . ' WHERE u.email = :email AND u.deleted_at IS NULL LIMIT 1',
            ['email' => $email],
        );

        return $row === null ? null : User::fromArray($row);
    }

    public function findById(int $id): ?User
    {
        $row = $this->fetchOne(
            self::SELECT . ' WHERE u.id = :id AND u.deleted_at IS NULL LIMIT 1',
            ['id' => $id],
        );

        return $row === null ? null : User::fromArray($row);
    }

    public function findByUuid(string $uuid): ?User
    {
        $row = $this->fetchOne(
            self::SELECT . ' WHERE u.uuid = :uuid AND u.deleted_at IS NULL LIMIT 1',
            ['uuid' => $uuid],
        );

        return $row === null ? null : User::fromArray($row);
    }

    public function existsByEmail(string $email): bool
    {
        return (bool) $this->fetchColumn(
            'SELECT 1 FROM users WHERE email = :email AND deleted_at IS NULL LIMIT 1',
            ['email' => $email],
        );
    }

    public function touchLastLogin(int $userId): void
    {
        $this->execute('UPDATE users SET last_login_at = NOW() WHERE id = :id', ['id' => $userId]);
    }

    public function updatePasswordHash(int $userId, string $passwordHash): void
    {
        $this->execute(
            'UPDATE users SET password_hash = :hash WHERE id = :id',
            ['hash' => $passwordHash, 'id' => $userId],
        );
    }

    // ---------------------------------------------------------------- listing

    /**
     * Whitelist of sortable columns.
     *
     * ORDER BY cannot be a bound parameter, so the client's `sort` value is
     * mapped through this array and anything unrecognised falls back to a safe
     * default. User input never reaches the SQL string.
     */
    private const SORTABLE = [
        'first_name'    => 'u.first_name',
        'last_name'     => 'u.last_name',
        'name'          => 'u.first_name',
        'email'         => 'u.email',
        'status'        => 'u.status',
        'role'          => 'r.level',
        'job_title'     => 'u.job_title',
        'created_at'    => 'u.created_at',
        'last_login_at' => 'u.last_login_at',
    ];

    /**
     * Paginated, searchable, sortable listing.
     *
     * @param array<string, mixed> $filters search, role, status, deleted
     *
     * @return array{items: list<User>, total: int}
     */
    public function paginate(array $filters, int $page, int $perPage, string $sort, string $direction): array
    {
        [$where, $bindings] = $this->buildFilters($filters);

        $total = (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id ' . $where,
            $bindings,
        );

        $column    = self::SORTABLE[$sort] ?? 'u.created_at';
        $ascending = strtolower($direction) === 'asc';

        // Both parts are interpolated only from values this class controls.
        $sql = sprintf(
            '%s %s ORDER BY %s %s, u.id %s LIMIT %d OFFSET %d',
            self::SELECT,
            $where,
            $column,
            $ascending ? 'ASC' : 'DESC',
            $ascending ? 'ASC' : 'DESC',
            $perPage,
            ($page - 1) * $perPage,
        );

        $rows = $this->fetchAll($sql, $bindings);

        return [
            'items' => array_map(static fn (array $row): User => User::fromArray($row), $rows),
            'total' => $total,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildFilters(array $filters): array
    {
        $clauses  = [];
        $bindings = [];

        // Soft-deleted accounts are hidden unless explicitly requested.
        $clauses[] = !empty($filters['deleted']) ? 'u.deleted_at IS NOT NULL' : 'u.deleted_at IS NULL';

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            // One placeholder, not one per column: native prepared statements
            // (EMULATE_PREPARES = false) reject a named parameter that appears
            // more than once. CONCAT_WS also lets "ada sterling" match across
            // the first/last name boundary in a single comparison.
            $clauses[] = "CONCAT_WS(' ', u.first_name, u.last_name, u.email, COALESCE(u.job_title, '')) LIKE :search";
            // Escape LIKE wildcards so a literal % cannot match everything.
            $bindings['search'] = '%' . addcslashes($search, '%_\\') . '%';
        }

        if (!empty($filters['role'])) {
            $clauses[]        = 'r.slug = :role';
            $bindings['role'] = (string) $filters['role'];
        }

        if (!empty($filters['status'])) {
            $clauses[]          = 'u.status = :status';
            $bindings['status'] = (string) $filters['status'];
        }

        return ['WHERE ' . implode(' AND ', $clauses), $bindings];
    }

    // ---------------------------------------------------------------- writing

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): int
    {
        return $this->insert('users', $attributes);
    }

    /**
     * @param array<string, mixed> $attributes Column => value, already validated.
     */
    public function update(int $id, array $attributes): void
    {
        if ($attributes === []) {
            return;
        }

        $assignments = implode(
            ', ',
            array_map(static fn (string $column): string => sprintf('%s = :%s', $column, $column), array_keys($attributes)),
        );

        $this->execute(
            sprintf('UPDATE users SET %s WHERE id = :id', $assignments),
            $attributes + ['id' => $id],
        );
    }

    public function updateStatus(int $id, string $status): void
    {
        $this->execute('UPDATE users SET status = :status WHERE id = :id', ['status' => $status, 'id' => $id]);
    }

    public function softDelete(int $id): void
    {
        $this->execute('UPDATE users SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
    }

    public function restore(int $id): void
    {
        $this->execute('UPDATE users SET deleted_at = NULL WHERE id = :id', ['id' => $id]);
    }

    /**
     * Includes soft-deleted rows — needed to restore an account.
     */
    public function findByIdWithTrashed(int $id): ?User
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE u.id = :id LIMIT 1', ['id' => $id]);

        return $row === null ? null : User::fromArray($row);
    }

    /**
     * Uniqueness check that ignores one row, for updates.
     */
    public function emailTaken(string $email, ?int $exceptId = null): bool
    {
        $sql      = 'SELECT 1 FROM users WHERE email = :email AND deleted_at IS NULL';
        $bindings = ['email' => $email];

        if ($exceptId !== null) {
            $sql .= ' AND id <> :id';
            $bindings['id'] = $exceptId;
        }

        return (bool) $this->fetchColumn($sql . ' LIMIT 1', $bindings);
    }

    /**
     * Guards against removing the last way into the system.
     */
    public function countActiveAdmins(?int $excludingId = null): int
    {
        $sql = "SELECT COUNT(*) FROM users u
                INNER JOIN roles r ON r.id = u.role_id
                WHERE r.slug = 'admin' AND u.status = 'active' AND u.deleted_at IS NULL";

        $bindings = [];

        if ($excludingId !== null) {
            $sql .= ' AND u.id <> :id';
            $bindings['id'] = $excludingId;
        }

        return (int) $this->fetchColumn($sql, $bindings);
    }

    /**
     * Every active admin - the "escalate to admin" recipient set for events
     * with no single natural project owner (see TaskService::move).
     *
     * @return list<array{id:int, email:string, full_name:string}>
     */
    public function activeAdmins(): array
    {
        return $this->fetchAll(
            "SELECT u.id, u.email, TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS full_name
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE r.slug = 'admin' AND u.status = 'active' AND u.deleted_at IS NULL",
        );
    }

    /** The user's current token_version (see migration 027); 0 if the user is gone. */
    public function tokenVersion(int $id): int
    {
        return (int) $this->fetchColumn('SELECT token_version FROM users WHERE id = :id', ['id' => $id]);
    }
}
