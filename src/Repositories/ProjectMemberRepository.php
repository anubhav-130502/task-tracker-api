<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\ProjectMember;

final class ProjectMemberRepository extends AbstractRepository
{
    private const SELECT = '
        SELECT pm.id, pm.project_id, pm.user_id, pm.role_id, pm.joined_at,
               u.uuid AS user_uuid, u.first_name, u.last_name, u.email,
               u.job_title, u.status AS user_status,
               r.name AS role_name, r.slug AS role_slug, r.level AS role_level
        FROM project_members pm
        INNER JOIN users u ON u.id = pm.user_id
        INNER JOIN roles r ON r.id = pm.role_id
    ';

    /**
     * @return list<ProjectMember>
     */
    public function forProject(int $projectId): array
    {
        $rows = $this->fetchAll(
            self::SELECT . ' WHERE pm.project_id = :project AND u.deleted_at IS NULL
                             ORDER BY r.level DESC, u.first_name ASC',
            ['project' => $projectId],
        );

        return array_map(static fn (array $row): ProjectMember => ProjectMember::fromArray($row), $rows);
    }

    public function find(int $projectId, int $userId): ?ProjectMember
    {
        $row = $this->fetchOne(
            self::SELECT . ' WHERE pm.project_id = :project AND pm.user_id = :user LIMIT 1',
            ['project' => $projectId, 'user' => $userId],
        );

        return $row === null ? null : ProjectMember::fromArray($row);
    }

    public function exists(int $projectId, int $userId): bool
    {
        return (bool) $this->fetchColumn(
            'SELECT 1 FROM project_members WHERE project_id = :project AND user_id = :user LIMIT 1',
            ['project' => $projectId, 'user' => $userId],
        );
    }

    public function add(int $projectId, int $userId, int $roleId, ?int $invitedBy = null): int
    {
        return $this->insert('project_members', [
            'project_id' => $projectId,
            'user_id'    => $userId,
            'role_id'    => $roleId,
            'invited_by' => $invitedBy,
        ]);
    }

    public function updateRole(int $projectId, int $userId, int $roleId): void
    {
        $this->execute(
            'UPDATE project_members SET role_id = :role WHERE project_id = :project AND user_id = :user',
            ['role' => $roleId, 'project' => $projectId, 'user' => $userId],
        );
    }

    public function remove(int $projectId, int $userId): int
    {
        return $this->execute(
            'DELETE FROM project_members WHERE project_id = :project AND user_id = :user',
            ['project' => $projectId, 'user' => $userId],
        );
    }

    /**
     * The role slug a user holds inside one project, or null if not a member.
     * Drives the "project manager" half of the authorisation rules.
     */
    public function roleSlugFor(int $projectId, int $userId): ?string
    {
        $slug = $this->fetchColumn(
            'SELECT r.slug FROM project_members pm
             INNER JOIN roles r ON r.id = pm.role_id
             WHERE pm.project_id = :project AND pm.user_id = :user LIMIT 1',
            ['project' => $projectId, 'user' => $userId],
        );

        return $slug === false || $slug === null ? null : (string) $slug;
    }

    /**
     * Every active manager of a project - the "notify the project manager"
     * recipient set for task status-change emails (see TaskService::move).
     *
     * @return list<array{id:int, email:string, full_name:string}>
     */
    public function managers(int $projectId): array
    {
        return $this->fetchAll(
            "SELECT u.id, u.email, TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS full_name
             FROM project_members pm
             INNER JOIN users u ON u.id = pm.user_id
             INNER JOIN roles r ON r.id = pm.role_id
             WHERE pm.project_id = :project AND r.slug = 'manager'
                   AND u.status = 'active' AND u.deleted_at IS NULL",
            ['project' => $projectId],
        );
    }

    /**
     * Tasks assigned to a member, used to warn before removing them.
     */
    public function assignedTaskCount(int $projectId, int $userId): int
    {
        return (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM tasks
             WHERE project_id = :project AND assignee_id = :user AND deleted_at IS NULL',
            ['project' => $projectId, 'user' => $userId],
        );
    }
}
