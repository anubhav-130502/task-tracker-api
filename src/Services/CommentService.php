<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Helpers\MentionText;
use App\Exceptions\ValidationException;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Repositories\ActivityLogRepository;
use App\Repositories\CommentRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\TaskRepository;
use App\Repositories\TaskWatcherRepository;
use Psr\Log\LoggerInterface;

/**
 * Task discussion: add, edit, delete, threaded one level deep, with
 * @[Name]-style mentions and an activity trail.
 *
 * Every method takes the acting user first, resolves the comment's task and
 * project, and runs CommentPolicy before touching data - the same shape as
 * TaskService, since a comment's permissions are entirely inherited from its
 * project (plus, for edit/delete, its own author).
 */
final class CommentService extends AbstractService
{
    /**
     * Matches the mention syntax the Angular editor inserts: @[Full Name|42],
     * 42 being the user's id. Older comments have plain @[Full Name], which
     * still resolves by name.
     */
    private const MENTION_PATTERN = MentionText::PATTERN;

    // A comment mentioning every member of a large project would otherwise
    // turn into that many synchronous notification writes + mail sends on
    // the request thread; a courtesy feature shouldn't cost that much.
    private const MAX_MENTIONS_PER_COMMENT = 20;

    public function __construct(
        private readonly CommentRepository $comments,
        private readonly TaskRepository $tasks,
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $projectMembers,
        private readonly ActivityLogRepository $activityLogs,
        private readonly NotificationRepository $notifications,
        private readonly MailService $mail,
        private readonly CommentPolicy $policy,
        private readonly LoggerInterface $logger,
        private readonly TaskWatcherRepository $watchers,
    ) {
    }

    /**
     * Every open comment of a task, threaded one level deep: top-level
     * comments each carry a `replies` array of their (also flat) children.
     *
     * @return list<array<string, mixed>>
     */
    public function list(User $actor, int $taskId): array
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        return $this->thread($this->comments->forTask($taskId));
    }

    /**
     * The activity feed for a task's discussion - who commented, replied,
     * edited or deleted, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function activity(User $actor, int $taskId): array
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        return array_map(
            static fn ($entry): array => $entry->toArray(),
            $this->activityLogs->forTask($taskId),
        );
    }

    /**
     * @param array<string, mixed> $data Already validated by CreateCommentRequestValidator.
     */
    public function create(User $actor, int $taskId, array $data, ?string $ip = null, ?string $userAgent = null): array
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);
        $role    = $this->projectRoleOf($project, $actor);

        $this->policy->assertCanCreate($actor, $project, $role);

        $parentId = $this->requireParent($task->id, $data['parent_comment_id'] ?? null);
        $body     = trim((string) $data['body']);

        $id = $this->comments->create([
            'task_id'           => $task->id,
            'user_id'           => $actor->id,
            'parent_comment_id' => $parentId,
            'body'              => $body,
        ]);

        $actorName = $this->displayName($actor);

        $this->activityLogs->log(
            $actor->id,
            $project->id,
            'comment',
            $id,
            $parentId === null ? 'created' : 'replied',
            sprintf('%s %s on %s', $actorName, $parentId === null ? 'commented' : 'replied', $task->taskKey),
            null,
            $ip,
            $userAgent,
        );

        $mentionedIds = $this->notifyMentions($actor, $task, $project, $id, $body);
        $this->notifyCommentAdded($actor, $task, $body, $mentionedIds);

        // Taking part in the conversation means wanting to hear how it goes.
        $this->watchers->watch($task->id, $actor->id);

        $this->logger->info('Comment created', ['actor_id' => $actor->id, 'task_id' => $task->id, 'comment_id' => $id]);

        return $this->requireComment($id)->toArray() + ['replies' => []];
    }

    /**
     * @param array<string, mixed> $data Already validated by UpdateCommentRequestValidator.
     */
    public function update(User $actor, int $commentId, array $data, ?string $ip = null, ?string $userAgent = null): array
    {
        $comment = $this->requireComment($commentId);
        $task    = $this->requireTask($comment->taskId);
        $project = $this->requireProject($task->projectId);
        $role    = $this->projectRoleOf($project, $actor);

        $this->policy->assertCanUpdate($actor, $project, $role, $comment);

        $body = trim((string) $data['body']);

        $this->comments->update($comment->id, [
            'body'      => $body,
            'is_edited' => 1,
            'edited_at' => date('Y-m-d H:i:s'),
        ]);

        $this->activityLogs->log(
            $actor->id,
            $project->id,
            'comment',
            $comment->id,
            'updated',
            sprintf('%s edited a comment on %s', $this->displayName($actor), $task->taskKey),
            ['before' => ['body' => $comment->body], 'after' => ['body' => $body]],
            $ip,
            $userAgent,
        );

        $this->notifyMentions($actor, $task, $project, $comment->id, $body);

        return $this->requireComment($comment->id)->toArray()
            + ['replies' => $this->replyArraysFor($comment->id)];
    }

    public function delete(User $actor, int $commentId, ?string $ip = null, ?string $userAgent = null): void
    {
        $comment = $this->requireComment($commentId);
        $task    = $this->requireTask($comment->taskId);
        $project = $this->requireProject($task->projectId);
        $role    = $this->projectRoleOf($project, $actor);

        $this->policy->assertCanDelete($actor, $project, $role, $comment);

        $this->comments->softDelete($comment->id);

        $this->activityLogs->log(
            $actor->id,
            $project->id,
            'comment',
            $comment->id,
            'deleted',
            sprintf('%s deleted a comment on %s', $this->displayName($actor), $task->taskKey),
            null,
            $ip,
            $userAgent,
        );

        $this->logger->info('Comment deleted', ['actor_id' => $actor->id, 'comment_id' => $comment->id]);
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

    private function requireTask(int $id): Task
    {
        $task = $this->tasks->findById($id);

        if ($task === null) {
            throw new NotFoundException('That task could not be found.');
        }

        return $task;
    }

    private function projectRoleOf(Project $project, User $actor): ?string
    {
        return $this->projectMembers->roleSlugFor($project->id, $actor->id);
    }

    private function requireComment(int $id): Comment
    {
        $comment = $this->comments->findById($id);

        if ($comment === null) {
            throw new NotFoundException('That comment could not be found.');
        }

        return $comment;
    }

    /**
     * Validates a client-supplied parent_comment_id: it must exist, belong to
     * the same task, and itself be a top-level comment - replies are capped
     * at one level deep, matching the comments migration's own note.
     */
    private function requireParent(int $taskId, mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $parent = $this->comments->findById((int) $raw);

        if ($parent === null || $parent->taskId !== $taskId) {
            throw new ValidationException(
                [['field' => 'parent_comment_id', 'message' => 'That comment does not belong to this task.']],
                'The given data was invalid.',
            );
        }

        if ($parent->parentCommentId !== null) {
            throw new ValidationException(
                [['field' => 'parent_comment_id', 'message' => 'Replies can only be one level deep.']],
                'The given data was invalid.',
            );
        }

        return $parent->id;
    }

    /**
     * Assembles a flat, oldest-first list of comments into top-level entries
     * each carrying their (flat) replies - one level, matching the schema.
     *
     * @param list<Comment> $flat
     *
     * @return list<array<string, mixed>>
     */
    private function thread(array $flat): array
    {
        $repliesByParent = [];

        foreach ($flat as $comment) {
            if ($comment->parentCommentId !== null) {
                $repliesByParent[$comment->parentCommentId][] = $comment->toArray();
            }
        }

        $topLevel = [];

        foreach ($flat as $comment) {
            if ($comment->parentCommentId === null) {
                $topLevel[] = $comment->toArray() + ['replies' => $repliesByParent[$comment->id] ?? []];
            }
        }

        return $topLevel;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function replyArraysFor(int $parentId): array
    {
        $replies = [];

        foreach ($this->comments->forTask($this->requireComment($parentId)->taskId) as $comment) {
            if ($comment->parentCommentId === $parentId) {
                $replies[] = $comment->toArray();
            }
        }

        return $replies;
    }

    private function displayName(User $user): string
    {
        return trim($user->firstName . ' ' . $user->lastName) ?: $user->email;
    }

    /**
     * Parses @[Full Name|id] mentions (and legacy @[Full Name]) out of a
     * comment body, resolves each against the project's membership - by id,
     * or by name for legacy ones - writes a notification row and sends
     * the "mentioned" email for every match - unmatched text (typos, a name
     * from another project) is left as literal text, not an error, since a
     * mention is a courtesy, not a validated reference.
     *
     * @return list<int> ids of every user who was mentioned (and thus
     *                    already emailed) - notifyCommentAdded() uses this to
     *                    avoid also sending them the more generic "someone
     *                    commented" email for the same comment.
     */
    private function notifyMentions(User $actor, Task $task, Project $project, int $commentId, string $body): array
    {
        if (preg_match_all(self::MENTION_PATTERN, $body, $matches) === 0) {
            return [];
        }

        $members = $this->projectMembers->forProject($project->id);
        $byId    = [];
        $byName  = [];

        foreach ($members as $member) {
            $byId[(int) $member->user['id']] = $member->user;

            // Two members with the same name make a name-only mention
            // ambiguous: rather than guess (and notify the wrong person),
            // such a name resolves to nobody.
            $key          = mb_strtolower(trim($member->user['full_name']));
            $byName[$key] = array_key_exists($key, $byName) ? null : $member->user;
        }

        $notified = [];

        foreach ($matches[1] as $i => $name) {
            if (count($notified) >= self::MAX_MENTIONS_PER_COMMENT) {
                break;
            }

            $id     = $matches[2][$i] ?? '';
            $person = $id !== ''
                ? ($byId[(int) $id] ?? null)
                : ($byName[mb_strtolower(trim($name))] ?? null);
            $userId = $person['id'] ?? null;

            // No self-notification, and never twice for the same comment.
            if ($person === null || $userId === $actor->id || isset($notified[$userId])) {
                continue;
            }

            $notified[$userId] = true;

            $this->notifications->create(
                $userId,
                $actor->id,
                $project->id,
                $task->id,
                'comment.mention',
                sprintf('%s mentioned you on %s', $this->displayName($actor), $task->taskKey),
                self::excerpt($body),
                ['comment_id' => $commentId, 'task_key' => $task->taskKey],
            );

            $this->mail->sendMention($person, $task, $actor, $body);
        }

        return array_keys($notified);
    }

    /**
     * "Comment added" goes to the task's reporter and assignee - the people
     * with an ongoing stake in the task - excluding the comment's own author
     * and anyone already mentioned (and thus already emailed something more
     * specific about this exact comment).
     *
     * @param list<int> $excludeUserIds
     */
    private function notifyCommentAdded(User $actor, Task $task, string $body, array $excludeUserIds): void
    {
        $exclude = array_fill_keys($excludeUserIds, true);
        $exclude[$actor->id] = true;

        $recipients = [];

        foreach ([$task->reporter, $task->assignee, ...$this->watchers->recipientsFor($task->id)] as $person) {
            if ($person === null || isset($exclude[$person['id']])) {
                continue;
            }

            $recipients[$person['id']] = $person;
        }

        $excerpt = self::excerpt($body);

        foreach ($recipients as $recipient) {
            $this->notifications->create(
                (int) $recipient['id'],
                $actor->id,
                $task->projectId,
                $task->id,
                'comment.added',
                sprintf('New comment on %s', $task->taskKey),
                $excerpt,
            );
            $this->mail->sendCommentAdded($recipient, $task, $actor, $body);
        }
    }

    /** Notification text: mentions as "@Name", not their markup; at most 200 characters. */
    private static function excerpt(string $body): string
    {
        $text = MentionText::readable($body);

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 197) . '...' : $text;
    }
}
