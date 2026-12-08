<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;

/**
 * Who may do what to a comment.
 *
 *   Admin              everything, on every comment
 *   Owner              of the parent project: full control of its comments
 *   Project Manager     create, view, and moderate (edit/delete) any comment
 *   Member              create, view; may only edit/delete their OWN comment
 *   Everyone else        no visibility at all
 *
 * This is the same shape as TaskPolicy (everyday participation is open to any
 * project member) except edit/delete additionally allow the comment's own
 * author - a rule with no equivalent on tasks, since a task has no single
 * "owner" the way a comment has a writer.
 */
final class CommentPolicy extends AbstractService
{
    public function __construct(private readonly ProjectPolicy $projectPolicy)
    {
    }

    public function assertCanView(User $actor, Project $project, ?string $projectRole): void
    {
        $this->projectPolicy->assertCanView($actor, $project, $projectRole);
    }

    public function assertCanCreate(User $actor, Project $project, ?string $projectRole): void
    {
        if ($this->projectPolicy->canView($actor, $project, $projectRole)) {
            // Allowed in principle - but an archived project is read-only.
            $this->projectPolicy->assertNotArchived($project);

            return;
        }

        throw new ForbiddenException('You do not have permission to comment on this project.');
    }

    public function assertCanUpdate(User $actor, Project $project, ?string $projectRole, Comment $comment): void
    {
        if ($comment->userId === $actor->id
            || $this->projectPolicy->canManage($actor, $project, $projectRole)
            || $this->projectPolicy->hasGlobal($actor, 'comments.moderate')) {
            // Allowed in principle - but an archived project is read-only.
            $this->projectPolicy->assertNotArchived($project);

            return;
        }

        throw new ForbiddenException('You can only edit your own comments.');
    }

    public function assertCanDelete(User $actor, Project $project, ?string $projectRole, Comment $comment): void
    {
        if ($comment->userId === $actor->id
            || $this->projectPolicy->canManage($actor, $project, $projectRole)
            || $this->projectPolicy->hasGlobal($actor, 'comments.moderate')) {
            // Allowed in principle - but an archived project is read-only.
            $this->projectPolicy->assertNotArchived($project);

            return;
        }

        throw new ForbiddenException('You can only delete your own comments.');
    }
}
