<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A card on a Kanban board.
 *
 * `task_key` (e.g. "TT-14") is derived, not stored: it is the parent project's
 * `code` joined to this row's own `task_number`, exactly how Jira-style keys
 * are built everywhere else in the schema's design notes.
 *
 * `position` is a manual ordering scoped to (board_id, board_status_id) - see
 * TaskRepository::reorder(). Moving a card between columns rewrites both its
 * board_status_id and every position in the two affected columns.
 */
final class Task extends AbstractModel
{
    public const TYPE_TASK  = 'task';
    public const TYPE_BUG   = 'bug';
    public const TYPE_STORY = 'story';
    public const TYPE_EPIC  = 'epic';

    public const TYPES = [self::TYPE_TASK, self::TYPE_BUG, self::TYPE_STORY, self::TYPE_EPIC];

    /** How a card can be closed; 'done' is the only one that counts as completed work in reports. */
    public const RESOLUTION_DONE = 'done';
    public const RESOLUTIONS     = ['done', 'wont_do', 'duplicate', 'cannot_reproduce'];

    private function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $projectId,
        public readonly int $boardId,
        public readonly int $boardStatusId,
        public readonly int $priorityId,
        public readonly ?int $parentTaskId,
        public readonly int $reporterId,
        public readonly ?int $assigneeId,
        public readonly int $taskNumber,
        public readonly string $taskKey,
        public readonly string $title,
        public readonly ?string $description,
        public readonly string $type,
        public readonly int $position,
        public readonly ?int $estimateMinutes,
        public readonly int $spentMinutes,
        public readonly ?string $dueDate,
        public readonly ?string $completedAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly array $priority,
        public readonly array $status,
        public readonly ?array $reporter,
        public readonly ?array $assignee,
        /** How the card was closed (RESOLUTIONS); null while it is open. */
        public readonly ?string $resolution = null,
        /** Relative size; null = not estimated. */
        public readonly ?float $storyPoints = null,
        public readonly ?int $epicId = null,
        /** {id, task_key, title} of the epic, when there is one. */
        public readonly ?array $epic = null,
        /** The sprint it is planned into; null = backlog. */
        public readonly ?int $sprintId = null,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes A tasks row joined with its
     *                                         project, priority, status and people.
     */
    public static function fromArray(array $attributes): static
    {
        $reporter = isset($attributes['reporter_uuid']) ? [
            'id'         => (int) $attributes['reporter_id'],
            'uuid'       => (string) $attributes['reporter_uuid'],
            'first_name' => (string) ($attributes['reporter_first_name'] ?? ''),
            'last_name'  => (string) ($attributes['reporter_last_name'] ?? ''),
            'full_name'  => trim(($attributes['reporter_first_name'] ?? '') . ' ' . ($attributes['reporter_last_name'] ?? '')),
            'email'      => (string) ($attributes['reporter_email'] ?? ''),
        ] : null;

        $assignee = isset($attributes['assignee_uuid']) && $attributes['assignee_id'] !== null ? [
            'id'         => (int) $attributes['assignee_id'],
            'uuid'       => (string) $attributes['assignee_uuid'],
            'first_name' => (string) ($attributes['assignee_first_name'] ?? ''),
            'last_name'  => (string) ($attributes['assignee_last_name'] ?? ''),
            'full_name'  => trim(($attributes['assignee_first_name'] ?? '') . ' ' . ($attributes['assignee_last_name'] ?? '')),
            'email'      => (string) ($attributes['assignee_email'] ?? ''),
        ] : null;

        return new self(
            id:               (int) $attributes['id'],
            uuid:             (string) $attributes['uuid'],
            projectId:        (int) $attributes['project_id'],
            boardId:          (int) $attributes['board_id'],
            boardStatusId:    (int) $attributes['board_status_id'],
            priorityId:       (int) $attributes['priority_id'],
            parentTaskId:     isset($attributes['parent_task_id']) ? (int) $attributes['parent_task_id'] : null,
            reporterId:       (int) $attributes['reporter_id'],
            assigneeId:       isset($attributes['assignee_id']) ? (int) $attributes['assignee_id'] : null,
            taskNumber:       (int) $attributes['task_number'],
            taskKey:          sprintf('%s-%d', (string) ($attributes['project_code'] ?? '?'), (int) $attributes['task_number']),
            title:            (string) $attributes['title'],
            description:      $attributes['description'] ?? null,
            type:             (string) ($attributes['type'] ?? self::TYPE_TASK),
            position:         (int) ($attributes['position'] ?? 0),
            estimateMinutes:  isset($attributes['estimate_minutes']) ? (int) $attributes['estimate_minutes'] : null,
            spentMinutes:     (int) ($attributes['spent_minutes'] ?? 0),
            dueDate:          $attributes['due_date'] ?? null,
            completedAt:      $attributes['completed_at'] ?? null,
            createdAt:        $attributes['created_at'] ?? null,
            updatedAt:        $attributes['updated_at'] ?? null,
            priority: [
                'id'    => (int) $attributes['priority_id'],
                'name'  => (string) ($attributes['priority_name'] ?? ''),
                'slug'  => (string) ($attributes['priority_slug'] ?? ''),
                'color' => (string) ($attributes['priority_color'] ?? '#64748B'),
                'level' => (int) ($attributes['priority_level'] ?? 0),
                'icon'  => $attributes['priority_icon'] ?? null,
            ],
            status: [
                'id'       => (int) $attributes['board_status_id'],
                'name'     => (string) ($attributes['status_name'] ?? ''),
                'slug'     => (string) ($attributes['status_slug'] ?? ''),
                'color'    => (string) ($attributes['status_color'] ?? '#94A3B8'),
                'category' => (string) ($attributes['status_category'] ?? 'todo'),
                'is_final' => (bool) ($attributes['status_is_final'] ?? false),
            ],
            reporter: $reporter,
            assignee: $assignee,
            resolution: $attributes['resolution'] ?? null,
            storyPoints: isset($attributes['story_points']) ? (float) $attributes['story_points'] : null,
            epicId: isset($attributes['epic_id']) ? (int) $attributes['epic_id'] : null,
            epic: isset($attributes['epic_number']) ? [
                'id'       => (int) $attributes['epic_id'],
                'task_key' => sprintf('%s-%d', (string) ($attributes['project_code'] ?? '?'), (int) $attributes['epic_number']),
                'title'    => (string) $attributes['epic_title'],
            ] : null,
            sprintId: isset($attributes['sprint_id']) ? (int) $attributes['sprint_id'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'               => $this->id,
            'uuid'             => $this->uuid,
            'project_id'       => $this->projectId,
            'board_id'         => $this->boardId,
            'board_status_id'  => $this->boardStatusId,
            'parent_task_id'   => $this->parentTaskId,
            'task_number'      => $this->taskNumber,
            'task_key'         => $this->taskKey,
            'title'            => $this->title,
            'description'      => $this->description,
            'type'             => $this->type,
            'position'         => $this->position,
            'estimate_minutes' => $this->estimateMinutes,
            'spent_minutes'    => $this->spentMinutes,
            'story_points'     => $this->storyPoints,
            'epic_id'          => $this->epicId,
            'epic'             => $this->epic,
            'sprint_id'        => $this->sprintId,
            'due_date'         => $this->dueDate,
            'completed_at'     => self::toIso8601($this->completedAt),
            'resolution'       => $this->resolution,
            'priority'         => $this->priority,
            'status'           => $this->status,
            'reporter'         => $this->reporter,
            'assignee'         => $this->assignee,
            'created_at'       => self::toIso8601($this->createdAt),
            'updated_at'       => self::toIso8601($this->updatedAt),
        ];
    }
}
