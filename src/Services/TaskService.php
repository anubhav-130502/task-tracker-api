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
use App\Repositories\LabelRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\PriorityRepository;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\TaskLabelRepository;
use App\Repositories\TaskRepository;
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

        return $task->toArray() + [
            'labels'      => $this->taskLabels->forTask($task->id),
            'attachments' => array_map(
                static fn (Attachment $attachment): array => $attachment->toArray(),
                $this->attachments->forTask($task->id),
            ),
        ];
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

        $attributes = [
            'uuid'             => Uuid::v4(),
            'project_id'       => $project->id,
            'board_id'         => $board->id,
            'board_status_id'  => (int) $status['id'],
            'priority_id'      => $priorityId,
            'reporter_id'      => $actor->id,
            'assignee_id'      => $assigneeId,
            'title'            => trim((string) $data['title']),
            'description'      => $this->nullable($data['description'] ?? null),
            'type'             => (string) ($data['type'] ?? Task::TYPE_TASK),
            'estimate_minutes' => $this->nullableInt($data['estimate_minutes'] ?? null),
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

        $attributes = [
            'title'            => trim((string) $data['title']),
            'description'      => $this->nullable($data['description'] ?? null),
            'type'             => (string) ($data['type'] ?? $task->type),
            'priority_id'      => $priorityId,
            'assignee_id'      => $assigneeId,
            'estimate_minutes' => array_key_exists('estimate_minutes', $data)
                ? $this->nullableInt($data['estimate_minutes'])
                : $task->estimateMinutes,
            'due_date' => array_key_exists('due_date', $data)
                ? $this->nullable($data['due_date'])
                : $task->dueDate,
        ];

        // Fields and labels change together or not at all.
        $this->tasks->atomically(function () use ($task, $attributes, $labelIds, $actor): void {
            $this->tasks->update($task->id, $attributes);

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

        foreach ([$task->reporter, $task->assignee] as $person) {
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
        $sourceStatus = $this->tasks->atomically(function () use ($actor, $project, $task, $targetStatus, $targetStatusId, $targetIndex, $ip, $userAgent): array {
            $this->boards->lockForUpdate($task->boardId);

            $current        = $this->requireTask($task->id);
            $sourceStatusId = $current->boardStatusId;
            $sourceStatus   = $sourceStatusId === $targetStatusId
                ? $targetStatus
                : $this->requireBoardStatus($task->boardId, $sourceStatusId);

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
                        '%s moved %s from %s to %s',
                        $this->displayName($actor),
                        $task->taskKey,
                        $sourceStatus['name'],
                        $targetStatus['name'],
                    ),
                    ['before' => ['status' => $sourceStatus['name']], 'after' => ['status' => $targetStatus['name']]],
                    $ip,
                    $userAgent,
                );
            }

            return $sourceStatus;
        });

        $sourceStatusId = (int) $sourceStatus['id'];

        // Notifications/email only after the move has committed.
        $updated = $this->requireTask($task->id);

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
            foreach ($this->watcherRecipients($updated, $actor) as $recipient) {
                $this->notifications->create(
                    (int) $recipient['id'],
                    $actor->id,
                    $project->id,
                    $updated->id,
                    'task.completed',
                    sprintf('%s was completed', $updated->taskKey),
                    $updated->title,
                );
                $this->mail->sendTaskCompleted($recipient, $updated, $actor);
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

    public function delete(User $actor, int $taskId): void
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanDelete($actor, $project, $this->projectRoleOf($project, $actor));

        $this->tasks->softDelete($task->id);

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

    public function removeAttachment(User $actor, int $attachmentId): void
    {
        $attachment = $this->requireAttachment($attachmentId);
        $task       = $this->requireTask($attachment->taskId);
        $project    = $this->requireProject($task->projectId);

        $this->policy->assertCanUpdate($actor, $project, $this->projectRoleOf($project, $actor));

        $this->attachments->softDelete($attachment->id);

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

        $labelsByTask = $this->taskLabels->forTasks($ids);
        $countsByTask = $this->attachments->countForTasks($ids);

        return array_map(
            static fn (Task $task): array => $task->toArray() + [
                'labels'           => $labelsByTask[$task->id] ?? [],
                'attachment_count' => $countsByTask[$task->id] ?? 0,
            ],
            $tasks,
        );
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
