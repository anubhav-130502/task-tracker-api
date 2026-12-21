<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Helpers\Paginator;
use App\Helpers\Uuid;
use App\Models\Attachment;
use App\Models\Board;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Repositories\ActivityLogRepository;
use App\Repositories\AttachmentRepository;
use App\Repositories\BoardRepository;
use App\Repositories\BoardStatusRepository;
use App\Repositories\BoardStatusTransitionRepository;
use App\Repositories\LabelRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\PriorityRepository;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\SprintRepository;
use App\Repositories\TaskLabelRepository;
use App\Repositories\TaskRepository;
use App\Repositories\TaskWatcherRepository;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;

/**
 * Kanban card administration: create, edit, drag between columns, delete,
 * plus the labels and attachments a card carries.
 *
 * Every method takes the acting user first, resolves the task's board and
 * project, and runs TaskPolicy before touching data - the same shape as
 * BoardService, since a task's permissions are entirely inherited from its
 * project.
 */
final class TaskService extends AbstractService
{
    /** Hard cap on one uploaded file - generous for documents/screenshots, small enough to keep storage/ sane. */
    private const MAX_ATTACHMENT_BYTES = 20 * 1024 * 1024;

    /**
     * The whole supported type surface: images, PDF, Word, Excel. Keyed by
     * mime type -> the extension an accepted file is stored under; nothing
     * outside this map is ever accepted, whatever the client claims.
     *
     * SVG is deliberately excluded from "images": an SVG can carry an
     * embedded <script>, which some browsers execute if the file is ever
     * opened as a top-level document - not worth the risk for this feature.
     *
     * @var array<string, string>
     */
    private const MIME_EXTENSIONS = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    /**
     * .docx/.xlsx are themselves zip archives, and some fileinfo magic
     * databases report them as a generic application/zip rather than their
     * specific OOXML type. detectMimeType() only trusts the claimed
     * extension for a zip that also contains the OOXML manifest - a plain
     * .zip renamed to .docx has no such manifest and is still rejected.
     *
     * @var array<string, string>
     */
    private const OOXML_EXTENSIONS = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public function __construct(
        private readonly TaskRepository $tasks,
        private readonly BoardRepository $boards,
        private readonly BoardStatusRepository $boardStatuses,
        private readonly BoardStatusTransitionRepository $transitions,
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $projectMembers,
        private readonly PriorityRepository $priorities,
        private readonly LabelRepository $labels,
        private readonly TaskLabelRepository $taskLabels,
        private readonly AttachmentRepository $attachments,
        private readonly ActivityLogRepository $activityLogs,
        private readonly NotificationRepository $notifications,
        private readonly MailService $mail,
        private readonly TaskPolicy $policy,
        private readonly LoggerInterface $logger,
        private readonly TaskWatcherRepository $watchers,
        private readonly TaskLinkService $links,
        private readonly SprintRepository $sprints,
        private readonly ProjectPolicy $projectPolicy,
    ) {
    }

    /**
     * Every open card on a board, each with its labels and attachment count -
     * the Kanban board's data source.
     *
     * @return list<array<string, mixed>>
     */
    public function list(User $actor, int $boardId, bool $includeOldDone = false): array
    {
        $board   = $this->requireBoard($boardId);
        $project = $this->requireProject($board->projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        // A scrum board shows the active sprint, and nothing between sprints:
        // the rest of its work is planned on the backlog.
        if ($board->type === Board::TYPE_SCRUM) {
            $active = $this->sprints->activeForBoard($board->id);

            return $active === null ? [] : $this->withExtras($this->tasks->forSprint((int) $active['id']));
        }

        return $this->withExtras($this->tasks->forBoard($boardId, $includeOldDone));
    }

    /**
     * A project-wide, searchable/filterable/paginated task list (the "all
     * issues" view) - a client that wants every card of one board unpaginated
     * for drag-and-drop uses list() instead.
     *
     * @param array<string, mixed> $query Already validated by ListTasksRequestValidator.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int|null>}
     */
    public function paginate(User $actor, int $projectId, array $query): array
    {
        $project = $this->requireProject($projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        $page    = Paginator::page($query['page'] ?? null);
        $perPage = Paginator::perPage($query['per_page'] ?? null);

        $result = $this->tasks->paginate(
            $projectId,
            $query,
            $page,
            $perPage,
            (string) ($query['sort'] ?? 'created_at'),
            (string) ($query['direction'] ?? 'desc'),
        );

        return Paginator::result($this->withExtras($result['items']), $result['total'], $page, $perPage);
    }

    /**
     * One person's tasks (the caller's own by default) across every project
     * the caller can see. Tasks in projects hidden from the caller are left
     * out, never reported.
     *
     * @param array<string, mixed> $query Already validated by ListAssignedTasksRequestValidator.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int|null>}
     */
    public function assigned(User $actor, array $query): array
    {
        $page    = Paginator::page($query['page'] ?? null);
        $perPage = Paginator::perPage($query['per_page'] ?? null);

        $result = $this->tasks->paginateAssigned(
            $this->projectPolicy->visibilityScope($actor),
            (int) ($query['assignee_id'] ?? $actor->id),
            $query,
            $page,
            $perPage,
            (string) ($query['sort'] ?? 'due_date'),
            (string) ($query['direction'] ?? 'asc'),
        );

        return Paginator::result($this->withExtras($result['items']), $result['total'], $page, $perPage);
    }

    /**
     * The people whose tasks assigned() can show the caller.
     *
     * @return list<array{id: int, full_name: string, open_tasks: int}>
     */
    public function assignees(User $actor): array
    {
        return $this->tasks->assignees($this->projectPolicy->visibilityScope($actor));
    }

    /**
     * One task in full, including every label and attachment - what the
     * task editor and a "view task" panel load.
     *
     * @return array<string, mixed>
     */
    public function show(User $actor, int $taskId): array
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        $parent = $task->parentTaskId !== null ? $this->tasks->findById($task->parentTaskId) : null;
        $counts = $this->tasks->subtaskCounts([$task->id])[$task->id] ?? [];

        return $task->toArray() + [
            'parent'      => $parent === null ? null : [
                'id'       => $parent->id,
                'task_key' => $parent->taskKey,
                'title'    => $parent->title,
            ],
            'subtasks'    => $this->withExtras($this->tasks->subtasksOf($task->id)),
            // Same counters the board's cards carry, so a card replaced by
            // this response (after an edit) keeps its subtask progress.
            'subtask_count' => $counts['total'] ?? 0,
            'subtasks_done' => $counts['done'] ?? 0,
            'sprint'        => $this->sprintSummary($task->sprintId),
            'epic_issues'   => $task->type === Task::TYPE_EPIC
                ? array_map(static fn (Task $issue): array => $issue->toArray(), $this->tasks->epicIssues($task->id))
                : null,
            'links'         => $this->links->visibleLinks($actor, $task),
            'watchers'      => $this->watchers->forTask($task->id),
            'is_watching'   => $this->watchers->isWatching($task->id, $actor->id),
            'labels'      => $this->taskLabels->forTask($task->id),
            'attachments' => array_map(
                static fn (Attachment $attachment): array => $attachment->toArray(),
                $this->attachments->forTask($task->id),
            ),
        ];
    }

    /**
     * One task by its key ("TT-12") - the standalone issue page's lookup.
     *
     * @return array<string, mixed>
     */
    public function showByKey(User $actor, string $key): array
    {
        $task = null;

        if (preg_match('/^\s*([A-Za-z][A-Za-z0-9]*)-(\d+)\s*$/', $key, $m) === 1) {
            $task = $this->tasks->findByKey(strtoupper($m[1]), (int) $m[2]);
        }

        if ($task === null) {
            throw new NotFoundException(sprintf('There is no issue %s.', strtoupper(trim($key))));
        }

        return $this->show($actor, $task->id);
    }

    /**
     * @param array<string, mixed> $data Already validated by CreateTaskRequestValidator.
     */
    public function create(User $actor, int $boardId, array $data, ?string $ip = null, ?string $userAgent = null): Task
    {
        $board   = $this->requireBoard($boardId);
        $project = $this->requireProject($board->projectId);
        $role    = $this->projectRoleOf($project, $actor);

        $this->policy->assertCanCreate($actor, $project, $role);

        $status = isset($data['board_status_id'])
            ? $this->requireBoardStatus($board->id, (int) $data['board_status_id'])
            : $this->requireDefaultBoardStatus($board->id);

        $priorityId = isset($data['priority_id']) ? (int) $data['priority_id'] : $this->priorities->defaultId();
        $this->requirePriority($priorityId);

        $assigneeId = $this->nullableInt($data['assignee_id'] ?? null);

        if ($assigneeId !== null) {
            $this->assertAssigneeIsMember($project->id, $assigneeId);
        }

        $labelIds = $this->requireLabelIds($project->id, $data['label_ids'] ?? null);
        $parentId = $this->resolveParent(null, $board->id, $data['parent_task_id'] ?? null);
        $type     = (string) ($data['type'] ?? Task::TYPE_TASK);
        $epicId   = $this->resolveEpic(null, $project->id, $type, $parentId, $data['epic_id'] ?? null);
        // A subtask is planned with its parent, whatever was sent.
        $sprintId = $parentId !== null
            ? $this->tasks->findById($parentId)?->sprintId
            : $this->resolveSprint($board->id, $type, $data['sprint_id'] ?? null);

        $attributes = [
            'uuid'             => Uuid::v4(),
            'parent_task_id'   => $parentId,
            'project_id'       => $project->id,
            'board_id'         => $board->id,
            'board_status_id'  => (int) $status['id'],
            'priority_id'      => $priorityId,
            'reporter_id'      => $actor->id,
            'assignee_id'      => $assigneeId,
            'title'            => trim((string) $data['title']),
            'description'      => $this->nullable($data['description'] ?? null),
            'type'             => $type,
            'estimate_minutes' => $this->nullableInt($data['estimate_minutes'] ?? null),
            'spent_minutes'    => (int) ($data['spent_minutes'] ?? 0),
            'story_points'     => self::points($data['story_points'] ?? null),
            'epic_id'          => $epicId,
            'sprint_id'        => $sprintId,
            'due_date'         => $this->nullable($data['due_date'] ?? null),
        ];

        // One unit: the row, its labels and its "created" activity entry
        // either all exist or none do. Previously a label-sync failure left a
        // label-less task behind while the client got a 500 - and retrying
        // created a duplicate. The board lock keeps nextPositionInStatus()
        // from handing two concurrent creates the same position.
        $id = $this->tasks->atomically(function () use ($actor, $board, $project, $status, $attributes, $labelIds, $ip, $userAgent): int {
            $this->boards->lockForUpdate($board->id);

            $attributes['position'] = $this->tasks->nextPositionInStatus((int) $status['id']);

            $id = $this->tasks->createNext($project->id, $attributes);

            // Created straight into a done column: it is closed from the start.
            if ((bool) $status['is_final']) {
                $this->tasks->stampCompletion($id, true);
                $this->tasks->update($id, ['resolution' => Task::RESOLUTION_DONE]);
            }

            if ($labelIds !== null) {
                $this->taskLabels->sync($id, $labelIds, $actor->id);
            }

            $this->activityLogs->log(
                $actor->id,
                $project->id,
                'task',
                $id,
                'created',
                sprintf('%s created %s', $this->displayName($actor), $this->requireTask($id)->taskKey),
                null,
                $ip,
                $userAgent,
            );

            return $id;
        });

        // Notifications and email only once the task is committed - never
        // for a task that ended up rolled back.
        $created = $this->requireTask($id);

        if ($created->assignee !== null && (int) $created->assignee['id'] !== $actor->id) {
            $this->notifications->create(
                (int) $created->assignee['id'],
                $actor->id,
                $project->id,
                $created->id,
                'task.assigned',
                sprintf('You were assigned %s', $created->taskKey),
                $created->title,
            );
            $this->mail->sendTaskAssigned($created->assignee, $created, $actor);
        }

        $this->logger->info('Task created', [
            'actor_id' => $actor->id,
            'board_id' => $board->id,
            'task_id'  => $id,
        ]);

        return $created;
    }

    /**
     * @param array<string, mixed> $data Already validated by UpdateTaskRequestValidator.
     */
    public function update(User $actor, int $taskId, array $data, ?string $ip = null, ?string $userAgent = null): Task
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanUpdate($actor, $project, $this->projectRoleOf($project, $actor));

        $priorityId = isset($data['priority_id']) ? (int) $data['priority_id'] : $task->priorityId;
        $this->requirePriority($priorityId);

        $assigneeId = array_key_exists('assignee_id', $data)
            ? $this->nullableInt($data['assignee_id'])
            : $task->assigneeId;

        // Only a CHANGED assignee is re-validated. An assignee who has since
        // left the project (or was removed before ProjectService started
        // unassigning on removal) must not make every other edit to the task
        // fail - the task stays editable, and picking a new assignee is
        // still checked.
        if ($assigneeId !== null && $assigneeId !== $task->assigneeId) {
            $this->assertAssigneeIsMember($project->id, $assigneeId);
        }

        $labelIds = $this->requireLabelIds($project->id, $data['label_ids'] ?? null);

        $parentId = array_key_exists('parent_task_id', $data)
            ? $this->resolveParent($task, $task->boardId, $data['parent_task_id'])
            : $task->parentTaskId;

        $type = (string) ($data['type'] ?? $task->type);

        // Absent = unchanged, except that becoming an epic or a subtask takes
        // an issue out of its epic (and out of its own sprint planning, below).
        if (array_key_exists('epic_id', $data)) {
            $epicId = $this->resolveEpic($task, $task->projectId, $type, $parentId, $data['epic_id']);
        } else {
            $epicId = $type === Task::TYPE_EPIC || $parentId !== null ? null : $task->epicId;
        }

        if ($parentId !== null) {
            $sprintId = $parentId === $task->parentTaskId ? $task->sprintId : $this->tasks->findById($parentId)?->sprintId;
        } elseif (array_key_exists('sprint_id', $data)) {
            // Refuses an epic, so asking to plan one is an error, not a no-op.
            $sprintId = $this->resolveSprint($task->boardId, $type, $data['sprint_id'], $type === Task::TYPE_EPIC ? null : $task->sprintId);
        } else {
            $sprintId = $type === Task::TYPE_EPIC ? null : $task->sprintId;
        }

        $attributes = [
            // Every field: absent = unchanged, explicit null = cleared. (A
            // missing description used to CLEAR it while a missing label_ids
            // left labels alone.)
            'title'            => array_key_exists('title', $data) ? trim((string) $data['title']) : $task->title,
            'description'      => array_key_exists('description', $data)
                ? $this->nullable($data['description'])
                : $task->description,
            'type'             => $type,
            'priority_id'      => $priorityId,
            'assignee_id'      => $assigneeId,
            'estimate_minutes' => array_key_exists('estimate_minutes', $data)
                ? $this->nullableInt($data['estimate_minutes'])
                : $task->estimateMinutes,
            'spent_minutes'    => array_key_exists('spent_minutes', $data)
                ? (int) ($data['spent_minutes'] ?? 0)
                : $task->spentMinutes,
            'due_date' => array_key_exists('due_date', $data)
                ? $this->nullable($data['due_date'])
                : $task->dueDate,
            'parent_task_id'   => $parentId,
            'story_points'     => array_key_exists('story_points', $data)
                ? self::points($data['story_points'])
                : $task->storyPoints,
            'epic_id'          => $epicId,
            'sprint_id'        => $sprintId,
        ];

        // A resolution belongs to a closed card only: it can be changed
        // ("done" -> "won't do"), but not added to or removed from a card's
        // open/closed state, which is its column's job.
        if (array_key_exists('resolution', $data)) {
            $isClosed = (bool) ($task->status['is_final'] ?? false);

            if ($isClosed && $data['resolution'] === null) {
                throw new ValidationException(
                    [['field' => 'resolution', 'message' => 'A card in a done column needs a resolution.']],
                    'The given data was invalid.',
                );
            }

            if (!$isClosed && $data['resolution'] !== null) {
                throw new ValidationException(
                    [['field' => 'resolution', 'message' => 'Only a card in a done column has a resolution. Move it there instead.']],
                    'The given data was invalid.',
                );
            }

            $attributes['resolution'] = $data['resolution'];
        }

        // Fields and labels change together or not at all.
        $this->tasks->atomically(function () use ($task, $attributes, $labelIds, $actor): void {
            $this->tasks->update($task->id, $attributes);

            if ($attributes['sprint_id'] !== $task->sprintId) {
                $this->tasks->setSprintForSubtasks($task->id, $attributes['sprint_id']);
            }

            // No longer an epic: its issues no longer belong to it.
            if ($task->type === Task::TYPE_EPIC && $attributes['type'] !== Task::TYPE_EPIC) {
                $this->tasks->clearEpic($task->id);
            }

            if ($labelIds !== null) {
                $this->taskLabels->sync($task->id, $labelIds, $actor->id);
            }
        });

        $updated = $this->requireTask($task->id);

        $this->logFieldChanges($actor, $project, $task, $updated, $attributes, $priorityId, $assigneeId, $ip, $userAgent);

        $this->logger->info('Task updated', [
            'actor_id' => $actor->id,
            'task_id'  => $task->id,
            'fields'   => array_keys($attributes),
        ]);

        return $updated;
    }

    /**
     * Splits one update() call into up to three activity rows - a general
     * "updated" plus, when they actually changed, dedicated "priority_changed"
     * and "assignment_changed" entries - so the timeline reads as distinct,
     * specific events rather than one vague "task updated" for everything.
     * Also the source of three of the six notification emails: task
     * assigned/reassigned and due date changed (see MailService).
     *
     * @param Task                  $before     The task as it was before this update.
     * @param Task                  $after      The task freshly reloaded after this update.
     * @param array<string, mixed>  $attributes The attributes just written (new values).
     */
    private function logFieldChanges(
        User $actor,
        Project $project,
        Task $before,
        Task $after,
        array $attributes,
        int $newPriorityId,
        ?int $newAssigneeId,
        ?string $ip,
        ?string $userAgent,
    ): void {
        $actorName = $this->displayName($actor);

        $generalFieldsChanged = $before->title !== $attributes['title']
            || $before->description !== $attributes['description']
            || $before->type !== $attributes['type']
            || $before->estimateMinutes !== $attributes['estimate_minutes']
            || $before->spentMinutes !== $attributes['spent_minutes']
            || $before->parentTaskId !== $attributes['parent_task_id']
            // Absent when the caller (a move) doesn't touch them.
            || $before->storyPoints !== (array_key_exists('story_points', $attributes) ? $attributes['story_points'] : $before->storyPoints)
            || $before->epicId !== (array_key_exists('epic_id', $attributes) ? $attributes['epic_id'] : $before->epicId)
            || $before->sprintId !== (array_key_exists('sprint_id', $attributes) ? $attributes['sprint_id'] : $before->sprintId)
            || ($attributes['resolution'] ?? $before->resolution) !== $before->resolution
            || $before->dueDate !== $attributes['due_date'];

        if ($generalFieldsChanged) {
            $this->activityLogs->log(
                $actor->id,
                $project->id,
                'task',
                $before->id,
                'updated',
                sprintf('%s updated %s', $actorName, $before->taskKey),
                [
                    'before' => ['title' => $before->title, 'description' => $before->description, 'type' => $before->type],
                    'after'  => ['title' => $attributes['title'], 'description' => $attributes['description'], 'type' => $attributes['type']],
                ],
                $ip,
                $userAgent,
            );
        }

        if ($newPriorityId !== $before->priorityId) {
            $oldName = $before->priority['name'] ?? 'unknown';
            $newName = $this->priorities->findById($newPriorityId)?->name ?? 'unknown';

            $this->activityLogs->log(
                $actor->id,
                $project->id,
                'task',
                $before->id,
                'priority_changed',
                sprintf('%s changed priority of %s from %s to %s', $actorName, $before->taskKey, $oldName, $newName),
                ['before' => ['priority' => $oldName], 'after' => ['priority' => $newName]],
                $ip,
                $userAgent,
            );
        }

        if ($newAssigneeId !== $before->assigneeId) {
            $oldName   = $before->assignee['full_name'] ?? null;
            $newPerson = $newAssigneeId !== null ? $this->memberPerson($project->id, $newAssigneeId) : null;
            $newName   = $newPerson['full_name'] ?? null;

            $description = match (true) {
                $oldName === null && $newName !== null => sprintf('%s assigned %s to %s', $actorName, $before->taskKey, $newName),
                $oldName !== null && $newName === null => sprintf('%s unassigned %s (was %s)', $actorName, $before->taskKey, $oldName),
                default => sprintf('%s reassigned %s from %s to %s', $actorName, $before->taskKey, $oldName, $newName),
            };

            $this->activityLogs->log(
                $actor->id,
                $project->id,
                'task',
                $before->id,
                'assignment_changed',
                $description,
                ['before' => ['assignee' => $oldName], 'after' => ['assignee' => $newName]],
                $ip,
                $userAgent,
            );

            // Notify the NEW assignee only - "assigned" when there was
            // nobody before, "reassigned" (with who had it) otherwise.
            // Unassigning has nobody left to notify.
            if ($newPerson !== null && (int) $newPerson['id'] !== $actor->id) {
                if ($oldName === null) {
                    $this->notifications->create(
                        (int) $newPerson['id'],
                        $actor->id,
                        $project->id,
                        $after->id,
                        'task.assigned',
                        sprintf('You were assigned %s', $after->taskKey),
                        $after->title,
                    );
                    $this->mail->sendTaskAssigned($newPerson, $after, $actor);
                } else {
                    $this->notifications->create(
                        (int) $newPerson['id'],
                        $actor->id,
                        $project->id,
                        $after->id,
                        'task.reassigned',
                        sprintf('%s was reassigned to you', $after->taskKey),
                        $after->title,
                    );
                    $this->mail->sendTaskReassigned($newPerson, $after, $actor, $oldName);
                }
            }
        }

        if ($before->dueDate !== $attributes['due_date']) {
            foreach ($this->watcherRecipients($after, $actor) as $recipient) {
                $this->notifications->create(
                    (int) $recipient['id'],
                    $actor->id,
                    $project->id,
                    $after->id,
                    'task.due_date_changed',
                    sprintf('Due date changed for %s', $after->taskKey),
                    $after->title,
                );
                $this->mail->sendDueDateChanged($recipient, $after, $actor, $before->dueDate, $attributes['due_date']);
            }
        }
    }

    private function memberPerson(int $projectId, int $userId): ?array
    {
        return $this->projectMembers->find($projectId, $userId)?->user;
    }

    /**
     * The task's reporter and assignee, deduplicated and with the acting
     * user excluded - the "who should hear about this" set for the events
     * that concern the whole task rather than one specific person (task
     * completed, due date changed). Comment-related emails compute their own
     * set in CommentService, since mentions take priority over this one.
     *
     * @return list<array{id:int, email:string, full_name:string}>
     */
    private function watcherRecipients(Task $task, User $actor): array
    {
        $recipients = [];

        foreach ([$task->reporter, $task->assignee, ...$this->watchers->recipientsFor($task->id)] as $person) {
            if ($person === null || (int) $person['id'] === $actor->id) {
                continue;
            }

            $recipients[$person['id']] = $person;
        }

        return array_values($recipients);
    }

    /**
     * Notifies a status change (see move()) to the people connected to THIS
     * task and project - no longer to every admin in the system, which sent
     * each admin a notification and an email for every card moved anywhere:
     *
     *   - the task's assignee and reporter, and
     *   - the project's managers, unless a project manager made the move
     *     (managers moving cards don't need to tell each other).
     *
     * An admin still hears about moves in projects where they are a project
     * manager, or on tasks they reported or are assigned.
     *
     * When the move completes the task, the assignee and reporter are left
     * out here: they get the more specific "task completed" notification
     * instead (see move()), rather than two for one drag.
     *
     * The actor is never notified about their own action, and each person
     * at most once even if they qualify more than one way.
     */
    private function notifyStatusChange(
        User $actor,
        Project $project,
        Task $task,
        string $fromStatusName,
        string $toStatusName,
        bool $completesTask,
    ): void {
        $recipients = [];

        if (!$completesTask) {
            foreach ($this->watcherRecipients($task, $actor) as $person) {
                $recipients[$person['id']] = $person;
            }
        }

        if ($this->actorRoleFor($actor, $project) !== Role::MANAGER) {
            foreach ($this->projectMembers->managers($project->id) as $manager) {
                if ((int) $manager['id'] !== $actor->id) {
                    $recipients[$manager['id']] = $manager;
                }
            }
        }

        foreach ($recipients as $recipient) {
            $this->notifications->create(
                (int) $recipient['id'],
                $actor->id,
                $project->id,
                $task->id,
                'task.status_changed',
                sprintf('%s moved from %s to %s', $task->taskKey, $fromStatusName, $toStatusName),
                $task->title,
            );
            $this->mail->sendTaskStatusChanged($recipient, $task, $actor, $fromStatusName, $toStatusName);
        }
    }

    /**
     * The tier that decides who gets escalated to in notifyStatusChange():
     * a global admin always counts as Admin; otherwise it is the actor's
     * role WITHIN this project (Manager or Employee, defaulting to Employee
     * for a member with no specific project role).
     */
    private function actorRoleFor(User $actor, Project $project): string
    {
        if ($actor->hasRole(Role::ADMIN)) {
            return Role::ADMIN;
        }

        return $this->projectRoleOf($project, $actor) === Role::MANAGER ? Role::MANAGER : Role::EMPLOYEE;
    }

    private function displayName(User $user): string
    {
        return trim($user->firstName . ' ' . $user->lastName) ?: $user->email;
    }

    /**
     * Move a card to a column and position - the drag-and-drop endpoint.
     *
     * $data['position'] is the 0-based index the card should land at in its
     * DESTINATION column, exactly what Angular CDK reports via its drop event
     * after the client's own optimistic splice. Every task in both the source
     * and destination columns is renumbered in one transaction so position
     * never has a gap or a duplicate.
     *
     * @param array<string, mixed> $data Already validated by MoveTaskRequestValidator.
     */
    public function move(User $actor, int $taskId, array $data, ?string $ip = null, ?string $userAgent = null): Task
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanMove($actor, $project, $this->projectRoleOf($project, $actor));

        $targetStatus   = $this->requireBoardStatus($task->boardId, (int) $data['board_status_id']);
        $targetIndex    = max(0, (int) $data['position']);
        $targetStatusId = (int) $targetStatus['id'];

        // The whole read-modify-write runs under the board lock (see
        // BoardRepository::lockForUpdate): concurrent moves on this board
        // queue up instead of each reordering from a stale snapshot. The
        // card's SOURCE column is re-read under that lock too - someone else
        // may have moved it since $task was loaded above.
        $changes = [];

        $sourceStatus = $this->tasks->atomically(function () use ($actor, $project, $task, $data, $targetStatus, $targetStatusId, $targetIndex, $ip, $userAgent, &$changes): array {
            $this->boards->lockForUpdate($task->boardId);

            $current        = $this->requireTask($task->id);
            $sourceStatusId = $current->boardStatusId;
            $sourceStatus   = $sourceStatusId === $targetStatusId
                ? $targetStatus
                : $this->requireBoardStatus($task->boardId, $sourceStatusId);

            // The board's workflow and the destination's requirements apply
            // only to a real change of column, never to reordering one.
            if ($sourceStatusId !== $targetStatusId) {
                $allowed = $this->transitions->allowedFrom($sourceStatusId);

                if ($allowed !== [] && !in_array($targetStatusId, $allowed, true)) {
                    throw new ValidationException(
                        [['field' => 'board_status_id', 'message' => sprintf(
                            "On this board, cards can't move from %s to %s.",
                            $sourceStatus['name'],
                            $targetStatus['name'],
                        )]],
                        sprintf("Cards can't move from %s to %s.", $sourceStatus['name'], $targetStatus['name']),
                    );
                }

                $changes = $this->transitionChanges($current, $project, $targetStatus, $data);
                $this->tasks->update($task->id, $changes);
            }

            $destinationIds = $this->tasks->idsInStatus($targetStatusId, $task->id);
            $index          = min($targetIndex, count($destinationIds));
            array_splice($destinationIds, $index, 0, [$task->id]);
            $this->tasks->reorder($targetStatusId, $destinationIds);

            if ($sourceStatusId !== $targetStatusId) {
                $sourceIds = $this->tasks->idsInStatus($sourceStatusId, $task->id);
                $this->tasks->reorder($sourceStatusId, $sourceIds);
            }

            if (!$sourceStatus['is_final'] && $targetStatus['is_final']) {
                $this->tasks->stampCompletion($task->id, true);
            } elseif ($sourceStatus['is_final'] && !$targetStatus['is_final']) {
                $this->tasks->stampCompletion($task->id, false);
            }

            // A same-column reorder is not a status change - only log when the
            // card actually crossed into a different column.
            if ($sourceStatusId !== $targetStatusId) {
                $this->activityLogs->log(
                    $actor->id,
                    $project->id,
                    'task',
                    $task->id,
                    'status_changed',
                    sprintf(
                        '%s moved %s from %s to %s%s',
                        $this->displayName($actor),
                        $task->taskKey,
                        $sourceStatus['name'],
                        $targetStatus['name'],
                        isset($changes['resolution']) && $changes['resolution'] !== Task::RESOLUTION_DONE
                            ? ' (' . self::resolutionLabel($changes['resolution']) . ')'
                            : '',
                    ),
                    [
                        'before' => ['status' => $sourceStatus['name'], 'resolution' => $current->resolution],
                        'after'  => ['status' => $targetStatus['name'], 'resolution' => $changes['resolution'] ?? null],
                    ],
                    $ip,
                    $userAgent,
                );
            }

            return $sourceStatus;
        });

        $sourceStatusId = (int) $sourceStatus['id'];

        // Notifications/email only after the move has committed.
        $updated = $this->requireTask($task->id);

        // An assignee or time spent given with the move is an edit like any
        // other: logged, and the new assignee told.
        if (array_key_exists('assignee_id', $changes) || array_key_exists('spent_minutes', $changes)) {
            $this->logFieldChanges(
                $actor,
                $project,
                $task,
                $updated,
                [
                    'title'            => $task->title,
                    'description'      => $task->description,
                    'type'             => $task->type,
                    'estimate_minutes' => $task->estimateMinutes,
                    'spent_minutes'    => $changes['spent_minutes'] ?? $task->spentMinutes,
                    'parent_task_id'   => $task->parentTaskId,
                    'due_date'         => $task->dueDate,
                ],
                $task->priorityId,
                $changes['assignee_id'] ?? $task->assigneeId,
                $ip,
                $userAgent,
            );
        }

        if ($sourceStatusId !== $targetStatusId) {
            $this->notifyStatusChange(
                $actor,
                $project,
                $updated,
                $sourceStatus['name'],
                $targetStatus['name'],
                !$sourceStatus['is_final'] && $targetStatus['is_final'],
            );
        }

        if (!$sourceStatus['is_final'] && $targetStatus['is_final']) {
            $completed = $updated->resolution === Task::RESOLUTION_DONE;

            foreach ($this->watcherRecipients($updated, $actor) as $recipient) {
                $this->notifications->create(
                    (int) $recipient['id'],
                    $actor->id,
                    $project->id,
                    $updated->id,
                    'task.completed',
                    $completed
                        ? sprintf('%s was completed', $updated->taskKey)
                        : sprintf('%s was closed as %s', $updated->taskKey, self::resolutionLabel((string) $updated->resolution)),
                    $updated->title,
                );

                // The "task completed" email is about delivered work only.
                if ($completed) {
                    $this->mail->sendTaskCompleted($recipient, $updated, $actor);
                }
            }
        }

        $this->logger->info('Task moved', [
            'actor_id' => $actor->id,
            'task_id'  => $task->id,
            'from'     => $sourceStatusId,
            'to'       => $targetStatusId,
            'position' => $targetIndex,
        ]);

        return $updated;
    }

    public function delete(User $actor, int $taskId, ?string $ip = null, ?string $userAgent = null): void
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanDelete($actor, $project, $this->projectRoleOf($project, $actor));

        // A card's subtasks go with it, with the same timestamp (so a restore
        // by hand can bring back exactly what went together).
        $subtasks = $this->tasks->subtasksOf($task->id);

        $this->tasks->atomically(function () use ($actor, $project, $task, $subtasks, $ip, $userAgent): void {
            $deletedAt = gmdate('Y-m-d H:i:s');
            $this->tasks->softDelete($task->id, $deletedAt);
            $this->tasks->softDeleteSubtasks($task->id, $deletedAt);

            if ($task->type === Task::TYPE_EPIC) {
                $this->tasks->clearEpic($task->id);
            }

            $this->activityLogs->log(
                $actor->id,
                $project->id,
                'task',
                $task->id,
                'deleted',
                sprintf('%s deleted %s (%s)', $this->displayName($actor), $task->taskKey, $task->title)
                    . ($subtasks === [] ? '' : sprintf(' and its %d %s', count($subtasks), count($subtasks) === 1 ? 'subtask' : 'subtasks')),
                $subtasks === [] ? null : ['subtasks' => array_map(static fn (Task $t): string => $t->taskKey, $subtasks)],
                $ip,
                $userAgent,
            );
        });

        $this->logger->info('Task deleted', ['actor_id' => $actor->id, 'task_id' => $task->id]);
    }

    // -------------------------------------------------------------------- attachments

    /**
     * Store an uploaded file against a task.
     *
     * Uploading is treated as editing the task (TaskPolicy::assertCanUpdate):
     * any project member may attach a file, matching how any member may
     * change the description.
     */
    public function uploadAttachment(
        User $actor,
        int $taskId,
        UploadedFileInterface $file,
        ?string $ip = null,
        ?string $userAgent = null,
    ): Attachment {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanUpdate($actor, $project, $this->projectRoleOf($project, $actor));

        if ($file->getError() !== UPLOAD_ERR_OK) {
            // The client only ever sees the friendly message below - log the
            // real PHP upload error code so a misconfigured ini limit or a
            // full disk isn't mistaken for a flaky one-off failure.
            $this->logger->warning('Attachment upload rejected: PHP reported an upload error', [
                'actor_id'   => $actor->id,
                'task_id'    => $task->id,
                'error_code' => $file->getError(),
                'error_reason' => self::uploadErrorReason($file->getError()),
            ]);

            throw new ValidationException(
                [['field' => 'file', 'message' => 'The file failed to upload. Please try again.']],
                'The given data was invalid.',
            );
        }

        $size = $file->getSize() ?? 0;

        if ($size <= 0) {
            $this->logger->warning('Attachment upload rejected: empty file', [
                'actor_id' => $actor->id,
                'task_id'  => $task->id,
                'filename' => $file->getClientFilename(),
            ]);

            throw new ValidationException(
                [['field' => 'file', 'message' => 'That file is empty.']],
                'The given data was invalid.',
            );
        }

        if ($size > self::MAX_ATTACHMENT_BYTES) {
            $this->logger->warning('Attachment upload rejected: file too large', [
                'actor_id'  => $actor->id,
                'task_id'   => $task->id,
                'size_bytes' => $size,
                'max_bytes'  => self::MAX_ATTACHMENT_BYTES,
            ]);

            throw new ValidationException(
                [['field' => 'file', 'message' => 'Files must be 20MB or smaller.']],
                'The given data was invalid.',
            );
        }

        $originalName     = mb_substr((string) ($file->getClientFilename() ?? 'file'), 0, 255);
        $claimedExtension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        $uuid        = Uuid::v4();
        $relativeDir = "storage/uploads/tasks/{$task->id}";
        $absoluteDir = base_path($relativeDir);

        if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0775, true) && !is_dir($absoluteDir)) {
            throw new \RuntimeException("Could not create upload directory: {$absoluteDir}");
        }

        // Landed under a NAME-ONLY temp path first (no extension yet): the
        // client-supplied filename, extension and Content-Type are entirely
        // attacker-controlled and are never trusted for the security
        // decision below - only what the bytes actually are.
        $tempPath = "{$absoluteDir}/{$uuid}.tmp";
        $file->moveTo($tempPath);

        $mimeType = $this->detectAttachmentMimeType($tempPath, $claimedExtension);

        if ($mimeType === null) {
            @unlink($tempPath);

            throw new ValidationException(
                [['field' => 'file', 'message' => 'That file type is not supported. Allowed: images, PDF, Word and Excel documents.']],
                'The given data was invalid.',
            );
        }

        $extension    = self::MIME_EXTENSIONS[$mimeType];
        $storedName   = "{$uuid}.{$extension}";
        $finalPath    = "{$absoluteDir}/{$storedName}";
        $relativePath = "{$relativeDir}/{$storedName}";

        if (!rename($tempPath, $finalPath)) {
            @unlink($tempPath);

            throw new \RuntimeException("Could not finalise uploaded file: {$finalPath}");
        }

        // The file is already on disk; if recording it fails, remove it again
        // rather than leave an orphan no row points to (and no cleanup finds).
        try {
            $id = $this->tasks->atomically(function () use ($uuid, $task, $actor, $originalName, $storedName, $relativePath, $mimeType, $extension, $size, $finalPath, $project, $ip, $userAgent): int {
                $id = $this->attachments->create([
                    'uuid'            => $uuid,
                    'task_id'         => $task->id,
                    'uploaded_by'     => $actor->id,
                    'original_name'   => $originalName,
                    'stored_name'     => $storedName,
                    'storage_path'    => $relativePath,
                    'mime_type'       => $mimeType,
                    'extension'       => $extension,
                    'size_bytes'      => $size,
                    'checksum_sha256' => hash_file('sha256', $finalPath) ?: null,
                ]);

                $this->activityLogs->log(
                    $actor->id,
                    $project->id,
                    'task',
                    $task->id,
                    'attachment_added',
                    sprintf('%s attached %s to %s', $this->displayName($actor), $originalName, $task->taskKey),
                    null,
                    $ip,
                    $userAgent,
                );

                return $id;
            });
        } catch (\Throwable $e) {
            @unlink($finalPath);

            throw $e;
        }

        $this->logger->info('Attachment uploaded', [
            'actor_id' => $actor->id,
            'task_id'  => $task->id,
            'attachment_id' => $id,
        ]);

        $attachment = $this->attachments->findById($id);

        if ($attachment === null) {
            throw new NotFoundException('That attachment could not be found.');
        }

        return $attachment;
    }

    /**
     * Sniffs the real content of an uploaded (already-on-disk) file and
     * returns its mime type ONLY if that type is one this app supports -
     * null means reject, whatever the client claimed.
     *
     * fileinfo reads the file's actual magic bytes, so renaming an
     * executable to "invoice.pdf" and forging the multipart Content-Type
     * header does not get past this - both are attacker-controlled and
     * neither is trusted.
     */
    private function detectAttachmentMimeType(string $absolutePath, string $claimedExtension): ?string
    {
        $detected = mime_content_type($absolutePath);

        if ($detected === false) {
            // A fileinfo/magic-database problem, not a bad upload - log it so a
            // misconfigured server is noticed instead of silently rejecting
            // every attachment.
            $this->logger->error('mime_content_type() failed to read an uploaded file', ['path' => $absolutePath]);
            $detected = null;
        }

        if ($detected !== null && isset(self::MIME_EXTENSIONS[$detected])) {
            return $detected;
        }

        // .docx/.xlsx are themselves zip archives; depending on the
        // installed magic database, fileinfo sometimes reports them as a
        // generic zip instead of their specific OOXML type. Only in that
        // case, and only when the extension claims to be one of them, peek
        // inside for the OOXML manifest before trusting it - a plain .zip
        // renamed to .docx has no such manifest and still gets rejected.
        if ($detected === 'application/zip' && isset(self::OOXML_EXTENSIONS[$claimedExtension])) {
            if ($this->looksLikeOoxmlDocument($absolutePath)) {
                return self::OOXML_EXTENSIONS[$claimedExtension];
            }
        }

        // Reached only once every allowance above has failed - log what
        // fileinfo actually saw so "not supported" is diagnosable instead of
        // a dead end (a browser reporting the wrong Content-Type, an
        // extension that doesn't match the real bytes, etc.).
        $this->logger->warning('Attachment upload rejected: unsupported file type', [
            'claimed_extension' => $claimedExtension,
            'detected_mime'     => $detected,
        ]);

        return null;
    }

    private function looksLikeOoxmlDocument(string $absolutePath): bool
    {
        $zip = new \ZipArchive();

        if ($zip->open($absolutePath) !== true) {
            return false;
        }

        $hasManifest = $zip->locateName('[Content_Types].xml') !== false;
        $zip->close();

        return $hasManifest;
    }

    /** Human-readable meaning of one of PHP's UPLOAD_ERR_* constants, for logging. */
    private static function uploadErrorReason(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE => 'Exceeds upload_max_filesize in php.ini.',
            UPLOAD_ERR_FORM_SIZE => 'Exceeds the MAX_FILE_SIZE the form specified.',
            UPLOAD_ERR_PARTIAL => 'Only part of the file was uploaded (connection interrupted).',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder on the server.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write the file to disk.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the upload.',
            default => "Unknown upload error code {$code}.",
        };
    }

    /**
     * @return array{path: string, name: string, mime: string, size: int}
     */
    public function attachmentForDownload(User $actor, int $attachmentId): array
    {
        $attachment = $this->requireAttachment($attachmentId);
        $task       = $this->requireTask($attachment->taskId);
        $project    = $this->requireProject($task->projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        $path = base_path($attachment->storagePath);

        // The row exists but the bytes don't (deleted by hand, lost in a
        // server move, ...): a clear 404 instead of a 200 with an empty body.
        if (!is_file($path)) {
            $this->logger->error('Attachment file missing from storage', [
                'attachment_id' => $attachment->id,
                'path'          => $attachment->storagePath,
            ]);

            throw new NotFoundException('That file is no longer available.');
        }

        return [
            'path' => $path,
            'name' => $attachment->originalName,
            'mime' => $attachment->mimeType,
            'size' => (int) filesize($path),
        ];
    }

    public function removeAttachment(User $actor, int $attachmentId, ?string $ip = null, ?string $userAgent = null): void
    {
        $attachment = $this->requireAttachment($attachmentId);
        $task       = $this->requireTask($attachment->taskId);
        $project    = $this->requireProject($task->projectId);

        $this->policy->assertCanUpdate($actor, $project, $this->projectRoleOf($project, $actor));

        $this->tasks->atomically(function () use ($actor, $project, $task, $attachment, $ip, $userAgent): void {
            $this->attachments->softDelete($attachment->id);

            $this->activityLogs->log(
                $actor->id,
                $project->id,
                'task',
                $task->id,
                'attachment_removed',
                sprintf('%s removed %s from %s', $this->displayName($actor), $attachment->originalName, $task->taskKey),
                null,
                $ip,
                $userAgent,
            );
        });

        // Only once the removal is recorded: a failed save keeps the file.
        $path = base_path($attachment->storagePath);

        if (is_file($path)) {
            @unlink($path);
        }

        $this->logger->info('Attachment deleted', [
            'actor_id' => $actor->id,
            'task_id'  => $task->id,
            'attachment_id' => $attachment->id,
        ]);
    }

    // ------------------------------------------------------------- helpers

    private function requireProject(int $id): Project
    {
        $project = $this->projects->findById($id);

        if ($project === null) {
            throw new NotFoundException('That project could not be found.');
        }

        return $project;
    }

    private function requireBoard(int $id): Board
    {
        $board = $this->boards->findById($id);

        if ($board === null) {
            throw new NotFoundException('That board could not be found.');
        }

        return $board;
    }

    private function requireTask(int $id): Task
    {
        $task = $this->tasks->findById($id);

        if ($task === null) {
            throw new NotFoundException('That task could not be found.');
        }

        return $task;
    }

    private function requireAttachment(int $id): Attachment
    {
        $attachment = $this->attachments->findById($id);

        if ($attachment === null) {
            throw new NotFoundException('That attachment could not be found.');
        }

        return $attachment;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireBoardStatus(int $boardId, int $statusId): array
    {
        $status = $this->boardStatuses->find($boardId, $statusId);

        if ($status === null) {
            throw new ValidationException(
                [['field' => 'board_status_id', 'message' => 'That column does not belong to this board.']],
                'The given data was invalid.',
            );
        }

        return $status;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireDefaultBoardStatus(int $boardId): array
    {
        $status = $this->boardStatuses->findDefault($boardId);

        if ($status === null) {
            throw new NotFoundException('This board has no columns to add a task to.');
        }

        return $status;
    }

    private function requirePriority(int $priorityId): void
    {
        if (!$this->priorities->exists($priorityId)) {
            throw new ValidationException(
                [['field' => 'priority_id', 'message' => 'That priority does not exist.']],
                'The given data was invalid.',
            );
        }
    }

    private function projectRoleOf(Project $project, User $actor): ?string
    {
        return $this->projectMembers->roleSlugFor($project->id, $actor->id);
    }

    private function assertAssigneeIsMember(int $projectId, int $userId): void
    {
        if (!$this->projectMembers->exists($projectId, $userId)) {
            throw new ValidationException(
                [['field' => 'assignee_id', 'message' => 'That user must be a member of the project to be assigned a task.']],
                'The given data was invalid.',
            );
        }
    }

    /**
     * Casts and validates a client-supplied label_ids array, rejecting any id
     * that does not belong to this project rather than silently dropping it.
     * Returns null when the field was not sent at all, so create()/update()
     * can tell "leave labels alone" apart from "clear every label".
     *
     * @return list<int>|null
     */
    private function requireLabelIds(int $projectId, mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        if (!is_array($raw)) {
            throw new ValidationException(
                [['field' => 'label_ids', 'message' => 'label_ids must be an array of label ids.']],
                'The given data was invalid.',
            );
        }

        $ids = array_values(array_unique(array_map('intval', $raw)));

        if ($ids === []) {
            return [];
        }

        $valid = $this->labels->idsBelongingTo($projectId, $ids);

        if (count($valid) !== count($ids)) {
            throw new ValidationException(
                [['field' => 'label_ids', 'message' => 'One or more labels do not belong to this project.']],
                'The given data was invalid.',
            );
        }

        return $ids;
    }

    /**
     * Merge each task's labels and attachment count onto its serialised
     * array in one batch per collection, rather than one query per card.
     *
     * @param list<Task> $tasks
     *
     * @return list<array<string, mixed>>
     */
    private function withExtras(array $tasks): array
    {
        $ids = array_map(static fn (Task $task): int => $task->id, $tasks);

        $labelsByTask   = $this->taskLabels->forTasks($ids);
        $countsByTask   = $this->attachments->countForTasks($ids);
        $subtasksByTask = $this->tasks->subtaskCounts($ids);

        return array_map(
            static fn (Task $task): array => $task->toArray() + [
                'labels'           => $labelsByTask[$task->id] ?? [],
                'attachment_count' => $countsByTask[$task->id] ?? 0,
                'subtask_count'    => $subtasksByTask[$task->id]['total'] ?? 0,
                'subtasks_done'    => $subtasksByTask[$task->id]['done'] ?? 0,
            ],
            $tasks,
        );
    }

    /**
     * What entering $target changes on the card, checked against the
     * column's required fields (board_statuses.required_fields):
     *
     *   - assignee / spent_time: the card must have one, or the move request
     *     supplies it (assignee_id / spent_minutes);
     *   - a final column always records a resolution - the one sent, or
     *     'done' when the column doesn't require an explicit choice; any
     *     other column clears it.
     *
     * Everything missing is reported at once, so the client can ask for it
     * all in one step.
     *
     * @param array<string, mixed> $target A board_statuses row.
     * @param array<string, mixed> $data   The validated move request.
     *
     * @return array<string, mixed> Columns to write on the task.
     */
    private function transitionChanges(Task $current, Project $project, array $target, array $data): array
    {
        $required = BoardStatusRepository::requiredFields($target['required_fields'] ?? '');
        $name     = (string) $target['name'];
        $changes  = [];
        $missing  = [];

        $assigneeId = $this->nullableInt($data['assignee_id'] ?? null);

        if ($assigneeId !== null && $assigneeId !== $current->assigneeId) {
            $this->assertAssigneeIsMember($project->id, $assigneeId);
            $changes['assignee_id'] = $assigneeId;
        }

        if (in_array('assignee', $required, true) && ($changes['assignee_id'] ?? $current->assigneeId) === null) {
            $missing[] = ['field' => 'assignee_id', 'message' => sprintf('Assign someone before moving it to %s.', $name)];
        }

        if (isset($data['spent_minutes'])) {
            $changes['spent_minutes'] = max(0, (int) $data['spent_minutes']);
        }

        if (in_array('spent_time', $required, true) && ($changes['spent_minutes'] ?? $current->spentMinutes) <= 0) {
            $missing[] = ['field' => 'spent_minutes', 'message' => sprintf('Log the time spent before moving it to %s.', $name)];
        }

        if ((bool) $target['is_final']) {
            $resolution = $data['resolution'] ?? null;

            if ($resolution === null && in_array('resolution', $required, true)) {
                $missing[] = ['field' => 'resolution', 'message' => sprintf('Choose how it was resolved before moving it to %s.', $name)];
            }

            $changes['resolution'] = $resolution ?? Task::RESOLUTION_DONE;
        } else {
            $changes['resolution'] = null;
        }

        if ($missing !== []) {
            throw new ValidationException($missing, sprintf('%s needs more before this card can move there.', $name));
        }

        return $changes;
    }

    public static function resolutionLabel(string $resolution): string
    {
        return match ($resolution) {
            'done'             => 'Done',
            'wont_do'          => "Won't do",
            'duplicate'        => 'Duplicate',
            'cannot_reproduce' => 'Cannot reproduce',
            default            => $resolution,
        };
    }

    /**
     * Validates a requested parent for $self (null while creating). One level
     * only: a subtask has no subtasks, and a card with subtasks can't become
     * one. The parent must be on the same board - a subtask is a card on the
     * board like any other.
     */
    /**
     * The epic an issue may belong to: an epic of the same project, and the
     * issue itself must be neither an epic nor a subtask.
     */
    private function resolveEpic(?Task $self, int $projectId, string $type, ?int $parentId, mixed $value): ?int
    {
        $epicId = $this->nullableInt($value);

        if ($epicId === null) {
            return null;
        }

        $fail = static fn (string $message): ValidationException => new ValidationException(
            [['field' => 'epic_id', 'message' => $message]],
            'The given data was invalid.',
        );

        if ($type === Task::TYPE_EPIC) {
            throw $fail('An epic cannot belong to another epic.');
        }

        if ($parentId !== null) {
            throw $fail('A subtask belongs to its parent, not to an epic.');
        }

        $epic = $this->tasks->findById($epicId);

        if ($epic === null || $epic->projectId !== $projectId || $epic->type !== Task::TYPE_EPIC || $epic->id === $self?->id) {
            throw $fail('Choose an epic of this project.');
        }

        return $epicId;
    }

    /**
     * The sprint an issue may be planned into: an unfinished sprint of the
     * same board. Epics are never planned; a subtask follows its parent
     * (handled by the caller). An issue may stay in its current sprint even
     * if that sprint has since closed.
     */
    private function resolveSprint(int $boardId, string $type, mixed $value, ?int $currentSprintId = null): ?int
    {
        $sprintId = $this->nullableInt($value);

        if ($sprintId === null || $sprintId === $currentSprintId) {
            return $sprintId;
        }

        $fail = static fn (string $message): ValidationException => new ValidationException(
            [['field' => 'sprint_id', 'message' => $message]],
            'The given data was invalid.',
        );

        if ($type === Task::TYPE_EPIC) {
            throw $fail('Epics are not planned into sprints; plan their issues instead.');
        }

        $sprint = $this->sprints->find($sprintId);

        if ($sprint === null || (int) $sprint['board_id'] !== $boardId) {
            throw $fail('Choose a sprint of this board.');
        }

        if ($sprint['state'] === 'closed') {
            throw $fail(sprintf('%s is already complete.', $sprint['name']));
        }

        return $sprintId;
    }

    /**
     * @return array{id: int, name: string, state: string}|null
     */
    private function sprintSummary(?int $sprintId): ?array
    {
        $sprint = $sprintId === null ? null : $this->sprints->find($sprintId);

        return $sprint === null ? null : ['id' => (int) $sprint['id'], 'name' => (string) $sprint['name'], 'state' => (string) $sprint['state']];
    }

    private static function points(mixed $value): ?float
    {
        // Rounded to the half point the column stores.
        return $value === null || $value === '' ? null : round((float) $value * 2) / 2;
    }

    private function resolveParent(?Task $self, int $boardId, mixed $value): ?int
    {
        $parentId = $this->nullableInt($value);

        if ($parentId === null) {
            return null;
        }

        $fail = static fn (string $message): ValidationException => new ValidationException(
            [['field' => 'parent_task_id', 'message' => $message]],
            'The given data was invalid.',
        );

        if ($self !== null && $parentId === $self->id) {
            throw $fail('A task cannot be its own parent.');
        }

        $parent = $this->tasks->findById($parentId);

        if ($parent === null || $parent->boardId !== $boardId) {
            throw $fail('The parent task must be on the same board.');
        }

        if ($parent->parentTaskId !== null) {
            throw $fail(sprintf('%s is itself a subtask; subtasks cannot have subtasks.', $parent->taskKey));
        }

        if ($self !== null && $self->parentTaskId !== $parentId && $this->tasks->hasSubtasks($self->id)) {
            throw $fail('This task has subtasks of its own, so it cannot become a subtask.');
        }

        return $parentId;
    }

    /**
     * The board's columns and workflow - for the board's live-update version
     * (see TaskController::index), called only after list() has authorised.
     *
     * @return array<string, mixed>
     */
    public function workflowOf(int $boardId): array
    {
        return [
            'statuses'    => $this->boardStatuses->forBoard($boardId),
            'transitions' => $this->transitions->forBoard($boardId),
            // A sprint starting or ending changes what a scrum board shows.
            'sprint'      => $this->sprints->activeForBoard($boardId)['id'] ?? null,
        ];
    }

    private function nullable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
