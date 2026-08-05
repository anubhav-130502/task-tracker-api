<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\ActivityLog;

/**
 * Append-only audit trail. `log()` is the only write this repository ever
 * performs - see ActivityLog for why there is no update/delete.
 */
final class ActivityLogRepository extends AbstractRepository
{
    private const SELECT = '
        SELECT al.id, al.user_id, al.project_id, al.subject_type, al.subject_id,
               al.action, al.description, al.created_at,
               u.uuid AS actor_uuid, u.first_name AS actor_first_name, u.last_name AS actor_last_name
        FROM activity_logs al
        LEFT JOIN users u ON u.id = al.user_id
    ';

    /**
     * The activity feed for one task: today that is only comment actions
     * (comment.task_id = :task), joined rather than filtered by a task_id
     * column - activity_logs is deliberately generic (subject_type/subject_id)
     * so it can log against any aggregate, not just comments.
     *
     * @return list<ActivityLog>
     */
    public function forTask(int $taskId): array
    {
        $rows = $this->fetchAll(
            self::SELECT . "
             WHERE (al.subject_type = 'task' AND al.subject_id = :task1)
                OR (al.subject_type = 'comment' AND al.subject_id IN (
                        SELECT id FROM comments WHERE task_id = :task2
                    ))
             ORDER BY al.created_at DESC, al.id DESC",
            ['task1' => $taskId, 'task2' => $taskId],
        );

        return array_map(static fn (array $row): ActivityLog => ActivityLog::fromArray($row), $rows);
    }

    /**
     * @param array<string, mixed>|null $changes Shape: {"before": {...}, "after": {...}}.
     */
    public function log(
        ?int $userId,
        ?int $projectId,
        string $subjectType,
        int $subjectId,
        string $action,
        ?string $description,
        ?array $changes = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): void {
        $bindings = [
            'user_id'      => $userId,
            'project_id'   => $projectId,
            'subject_type' => $subjectType,
            'subject_id'   => $subjectId,
            'action'       => $action,
            'description'  => $description,
            'changes'      => $changes === null ? null : json_encode($changes, JSON_THROW_ON_ERROR),
            'user_agent'   => $userAgent,
        ];

        // INET6_ATON() rejects an empty/invalid string, so the column is only
        // populated when a real address was captured (see RequestContext).
        if ($ipAddress !== null) {
            $bindings['ip_address'] = $ipAddress;
        }

        $this->run(
            'INSERT INTO activity_logs
                (user_id, project_id, subject_type, subject_id, action, description, changes, ip_address, user_agent)
             VALUES
                (:user_id, :project_id, :subject_type, :subject_id, :action, :description, :changes,
                 ' . ($ipAddress !== null ? 'INET6_ATON(:ip_address)' : 'NULL') . ', :user_agent)',
            $bindings,
        );
    }
}
