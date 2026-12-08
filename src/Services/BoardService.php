<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\Board;
use App\Models\Project;
use App\Models\User;
use App\Repositories\BoardMemberRepository;
use App\Repositories\BoardRepository;
use App\Repositories\BoardStatusRepository;
use App\Repositories\BoardStatusTransitionRepository;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\TaskRepository;
use Psr\Log\LoggerInterface;

/**
 * Board administration.
 *
 * As with ProjectService, every method takes the acting user first, resolves
 * the parent project, and runs the policy before touching data. A board's
 * permissions are entirely inherited from its project - there is no board
 * owner and no board-level role.
 */
final class BoardService extends AbstractService
{
    public function __construct(
        private readonly BoardRepository $boards,
        private readonly BoardMemberRepository $boardMembers,
        private readonly BoardStatusRepository $boardStatuses,
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $projectMembers,
        private readonly BoardPolicy $policy,
        private readonly LoggerInterface $logger,
        private readonly TaskRepository $tasks,
        private readonly BoardStatusTransitionRepository $transitions,
        private readonly PlanningService $planning,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(User $actor, int $projectId): array
    {
        $project = $this->requireProject($projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        return array_map(
            static fn (Board $board): array => $board->toArray(),
            $this->boards->forProject($projectId),
        );
    }

    /**
     * A board plus its members and its columns.
     *
     * @return array<string, mixed>
     */
    public function show(User $actor, int $boardId): array
    {
        $board   = $this->requireBoard($boardId);
        $project = $this->requireProject($board->projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        return $board->toArray() + [
            'members'  => array_map(
                static fn ($member): array => $member->toArray(),
                $this->boardMembers->forBoard($boardId),
            ),
            'statuses' => $this->boardStatuses->forBoard($boardId),
            // The workflow: restricted columns and where their cards may go.
            'transitions' => $this->transitions->forBoard($boardId),
            // Scrum boards: the sprint the board is showing, or null between sprints.
            'active_sprint' => $board->type === Board::TYPE_SCRUM ? $this->planning->activeSprint($boardId) : null,
        ];
    }

    /**
     * @param array<string, mixed> $data Already validated by CreateBoardRequestValidator.
     */
    public function create(User $actor, int $projectId, array $data): Board
    {
        $project = $this->requireProject($projectId);
        $role    = $this->projectRoleOf($project, $actor);

        $this->policy->assertCanCreate($actor, $project, $role);

        $name = trim((string) $data['name']);
        $this->assertNameAvailable($projectId, $name);

        $type = (string) ($data['type'] ?? Board::TYPE_KANBAN);

        // The project's first board is always its default; afterwards it is
        // only default when explicitly requested.
        $isFirstBoard = $this->boards->countForProject($projectId) === 0;
        $wantsDefault = $isFirstBoard || filter_var($data['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $id = $this->boards->create([
            'project_id'  => $projectId,
            'name'        => $name,
            'description' => $this->nullable($data['description'] ?? null),
            'type'        => $type,
            'position'    => $this->boards->nextPosition($projectId),
            'is_default'  => $wantsDefault ? 1 : 0,
            'created_by'  => $actor->id,
        ]);

        // A project must never have two boards flagged default at once.
        if ($wantsDefault && !$isFirstBoard) {
            $this->boards->clearDefault($projectId, $id);
        }

        // Otherwise the board would have no columns at all and be unusable.
        $this->boardStatuses->seedDefaultsFor($id, $type);

        // Board membership follows project membership (see
        // BoardMemberRepository::addAllProjectMembersToBoard()), so a brand
        // new board starts with everyone the project already has, instead of
        // requiring them to be re-added one board at a time.
        $this->boardMembers->addAllProjectMembersToBoard($id, $projectId, $actor->id);

        $this->logger->info('Board created', [
            'actor_id'   => $actor->id,
            'project_id' => $projectId,
            'board_id'   => $id,
            'type'       => $type,
        ]);

        return $this->requireBoard($id);
    }

    /**
     * @param array<string, mixed> $data Already validated by UpdateBoardRequestValidator.
     */
    public function update(User $actor, int $boardId, array $data): Board
    {
        $board   = $this->requireBoard($boardId);
        $project = $this->requireProject($board->projectId);
        $role    = $this->projectRoleOf($project, $actor);

        $this->policy->assertCanUpdate($actor, $project, $role);

        $name = trim((string) $data['name']);

        if ($name !== $board->name) {
            $this->assertNameAvailable($project->id, $name, $board->id);
        }

        $attributes = [
            'name'        => $name,
            'description' => $this->nullable($data['description'] ?? null),
        ];

        if (array_key_exists('is_default', $data)) {
            $wantsDefault = filter_var($data['is_default'], FILTER_VALIDATE_BOOLEAN);

            if ($wantsDefault && !$board->isDefault) {
                $this->boards->clearDefault($project->id, $board->id);
                $attributes['is_default'] = 1;
            } elseif (!$wantsDefault && $board->isDefault) {
                // A project always needs exactly one default board to open by
                // default; taking the only one away has nothing to replace it.
                throw new ValidationException(
                    [['field' => 'is_default', 'message' => 'A project must always have one default board. Make another board the default instead.']],
                    'The given data was invalid.',
                );
            }
        }

        $this->boards->update($board->id, $attributes);

        $this->logger->info('Board updated', [
            'actor_id'   => $actor->id,
            'board_id'   => $board->id,
            'fields'     => array_keys($attributes),
        ]);

        return $this->requireBoard($board->id);
    }

    /**
     * Make this board the project's default, demoting whichever board held
     * that flag before.
     */
    public function setDefault(User $actor, int $boardId): Board
    {
        $board   = $this->requireBoard($boardId);
        $project = $this->requireProject($board->projectId);

        $this->policy->assertCanUpdate($actor, $project, $this->projectRoleOf($project, $actor));

        if ($board->isDefault) {
            throw new ValidationException(
                [['field' => 'is_default', 'message' => 'This board is already the default.']],
                'This board is already the default.',
            );
        }

        $this->boards->clearDefault($project->id, $board->id);
        $this->boards->setDefaultFlag($board->id, true);

        $this->logger->info('Board set as default', ['actor_id' => $actor->id, 'board_id' => $board->id]);

        return $this->requireBoard($board->id);
    }

    public function delete(User $actor, int $boardId): void
    {
        $board   = $this->requireBoard($boardId);
        $project = $this->requireProject($board->projectId);

        $this->policy->assertCanDelete($actor, $project, $this->projectRoleOf($project, $actor));

        // The board's cards go with it, in one step and with one shared
        // timestamp. Left behind, they would keep showing up everywhere that
        // lists tasks without joining boards - the project-wide task list,
        // the dashboard, reports, search - and stay editable via /tasks/{id}.
        $deletedAt    = gmdate('Y-m-d H:i:s');
        $tasksDeleted = $this->tasks->atomically(function () use ($board, $deletedAt): int {
            $this->boards->softDelete($board->id, $deletedAt);

            return $this->tasks->softDeleteForBoard($board->id, $deletedAt);
        });

        // Losing the default board must not leave the project without one, so
        // the longest-standing survivor is promoted automatically.
        if ($board->isDefault) {
            $next = $this->boards->earliestRemaining($project->id, $board->id);

            if ($next !== null) {
                $this->boards->setDefaultFlag($next, true);
            }
        }

        $this->logger->info('Board deleted', [
            'actor_id'      => $actor->id,
            'board_id'      => $board->id,
            'tasks_deleted' => $tasksDeleted,
        ]);
    }

    // ------------------------------------------------------------- members

    /**
     * @return list<array<string, mixed>>
     */
    public function members(User $actor, int $boardId): array
    {
        $board   = $this->requireBoard($boardId);
        $project = $this->requireProject($board->projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        return array_map(
            static fn ($member): array => $member->toArray(),
            $this->boardMembers->forBoard($boardId),
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>> The updated member list.
     */
    public function addMember(User $actor, int $boardId, array $data): array
    {
        $board   = $this->requireBoard($boardId);
        $project = $this->requireProject($board->projectId);

        $this->policy->assertCanManageMembers($actor, $project, $this->projectRoleOf($project, $actor));

        $userId = (int) $data['user_id'];

        // Board membership is a SUBSET of project membership - joining a board
        // without first belonging to its project would leave the person with
        // board access to work that, per the project's own membership list,
        // they otherwise have no part in.
        if (!$this->projectMembers->exists($project->id, $userId)) {
            throw new ValidationException(
                [['field' => 'user_id', 'message' => 'That user must be a member of the project before joining this board.']],
                'The given data was invalid.',
            );
        }

        if ($this->boardMembers->exists($boardId, $userId)) {
            throw new ValidationException(
                [['field' => 'user_id', 'message' => 'That user is already a member of this board.']],
                'The given data was invalid.',
            );
        }

        $this->boardMembers->add($boardId, $userId, $actor->id);

        $this->logger->info('Board member added', [
            'actor_id' => $actor->id,
            'board_id' => $boardId,
            'user_id'  => $userId,
        ]);

        return $this->members($actor, $boardId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function removeMember(User $actor, int $boardId, int $userId): array
    {
        $board   = $this->requireBoard($boardId);
        $project = $this->requireProject($board->projectId);

        $this->policy->assertCanManageMembers($actor, $project, $this->projectRoleOf($project, $actor));

        if (!$this->boardMembers->exists($boardId, $userId)) {
            throw new NotFoundException('That user is not a member of this board.');
        }

        $this->boardMembers->remove($boardId, $userId);

        $this->logger->info('Board member removed', [
            'actor_id' => $actor->id,
            'board_id' => $boardId,
            'user_id'  => $userId,
        ]);

        return $this->members($actor, $boardId);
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

    private function projectRoleOf(Project $project, User $actor): ?string
    {
        return $this->projectMembers->roleSlugFor($project->id, $actor->id);
    }

    private function assertNameAvailable(int $projectId, string $name, ?int $exceptId = null): void
    {
        if ($this->boards->nameTaken($projectId, $name, $exceptId)) {
            throw new ValidationException(
                [['field' => 'name', 'message' => 'A board with that name already exists in this project.']],
                'The given data was invalid.',
            );
        }
    }

    private function nullable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
