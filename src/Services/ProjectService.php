<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Helpers\Paginator;
use App\Helpers\Uuid;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Repositories\BoardMemberRepository;
use App\Repositories\BoardRepository;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\RoleRepository;
use App\Repositories\TaskRepository;
use App\Repositories\UserRepository;
use Psr\Log\LoggerInterface;

/**
 * Project administration.
 *
 * As with UserService, every method takes the acting user first and runs the
 * policy before touching data.
 */
final class ProjectService extends AbstractService
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $members,
        private readonly UserRepository $users,
        private readonly RoleRepository $roles,
        private readonly ProjectPolicy $policy,
        private readonly LoggerInterface $logger,
        private readonly BoardMemberRepository $boardMembers,
        private readonly TaskRepository $tasks,
        private readonly BoardRepository $boards,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int|null>}
     */
    public function list(User $actor, array $query): array
    {
        $page    = Paginator::page($query['page'] ?? 1);
        $perPage = Paginator::perPage($query['per_page'] ?? Paginator::DEFAULT_PER_PAGE);

        $result = $this->projects->paginate(
            filters: [
                'search'   => $query['search'] ?? null,
                'status'   => $query['status'] ?? null,
                'owner_id' => $query['owner_id'] ?? null,
                'archived' => $query['archived'] ?? null,
            ],
            page: $page,
            perPage: $perPage,
            sort: (string) ($query['sort'] ?? 'created_at'),
            direction: (string) ($query['direction'] ?? 'desc'),
            visibleToUserId: $this->policy->visibilityScope($actor),
        );

        return Paginator::result(
            array_map(static fn (Project $project): array => $project->toArray(), $result['items']),
            $result['total'],
            $page,
            $perPage,
        );
    }

    /**
     * A project plus its member list.
     *
     * @return array<string, mixed>
     */
    public function show(User $actor, int $id): array
    {
        $project = $this->requireProject($id);

        $this->policy->assertCanView($actor, $project, $this->members->roleSlugFor($id, $actor->id));

        return $project->toArray() + [
            'members' => array_map(
                static fn ($member): array => $member->toArray(),
                $this->members->forProject($id),
            ),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(User $actor, array $data): Project
    {
        $this->policy->assertCanCreate($actor);

        $code = $this->normaliseCode((string) $data['code']);
        $this->assertCodeAvailable($code);

        $owner = $this->resolveOwner($actor, $data['owner_id'] ?? null);

        $id = $this->projects->create([
            'uuid'        => Uuid::v4(),
            'owner_id'    => $owner->id,
            'code'        => $code,
            'name'        => trim((string) $data['name']),
            'description' => $this->nullable($data['description'] ?? null),
            'color'       => (string) ($data['color'] ?? '#2563EB'),
            'status'      => (string) ($data['status'] ?? Project::STATUS_ACTIVE),
            'is_private'  => isset($data['is_private']) ? (int) filter_var($data['is_private'], FILTER_VALIDATE_BOOLEAN) : 1,
            'start_date'  => $this->nullable($data['start_date'] ?? null),
            'due_date'    => $this->nullable($data['due_date'] ?? null),
        ]);

        // The owner is always a member, with the project-level Manager role, so
        // member listings and permission checks do not need to special-case them.
        $managerRole = $this->roles->findBySlug(Role::MANAGER);

        if ($managerRole !== null && !$this->members->exists($id, $owner->id)) {
            $this->members->add($id, $owner->id, $managerRole->id, $actor->id);
        }

        $this->logger->info('Project created', [
            'actor_id'   => $actor->id,
            'project_id' => $id,
            'code'       => $code,
        ]);

        return $this->requireProject($id);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(User $actor, int $id, array $data): Project
    {
        $project = $this->requireProject($id);
        $role    = $this->members->roleSlugFor($id, $actor->id);

        $this->policy->assertCanUpdate($actor, $project, $role);

        $attributes = [
            'name'        => trim((string) $data['name']),
            'description' => $this->nullable($data['description'] ?? null),
        ];

        if (array_key_exists('color', $data)) {
            $attributes['color'] = (string) $data['color'];
        }

        if (array_key_exists('status', $data)) {
            $attributes['status'] = (string) $data['status'];
        }

        if (array_key_exists('is_private', $data)) {
            $attributes['is_private'] = (int) filter_var($data['is_private'], FILTER_VALIDATE_BOOLEAN);
        }

        foreach (['start_date', 'due_date'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $this->nullable($data[$field]);
            }
        }

        // The key appears in every task reference, so changing it is allowed but
        // still guarded by the uniqueness rule.
        if (array_key_exists('code', $data)) {
            $code = $this->normaliseCode((string) $data['code']);

            if ($code !== $project->code) {
                $this->assertCodeAvailable($code, $project->id);
                $attributes['code'] = $code;
            }
        }

        if (array_key_exists('owner_id', $data) && (int) $data['owner_id'] !== $project->ownerId) {
            $this->policy->assertCanTransferOwnership($actor, $project);

            $newOwner                = $this->resolveOwner($actor, $data['owner_id']);
            $attributes['owner_id']  = $newOwner->id;

            $managerRole = $this->roles->findBySlug(Role::MANAGER);

            if ($managerRole !== null && !$this->members->exists($project->id, $newOwner->id)) {
                $this->members->add($project->id, $newOwner->id, $managerRole->id, $actor->id);
                $this->boardMembers->addUserToProjectBoards($project->id, $newOwner->id, $actor->id);
            }
        }

        $this->projects->update($project->id, $attributes);

        $this->logger->info('Project updated', [
            'actor_id'   => $actor->id,
            'project_id' => $project->id,
            'fields'     => array_keys($attributes),
        ]);

        return $this->requireProject($project->id);
    }

    public function archive(User $actor, int $id): Project
    {
        $project = $this->requireProject($id);

        $this->policy->assertCanArchive($actor, $project, $this->members->roleSlugFor($id, $actor->id));

        if ($project->isArchived()) {
            throw new ValidationException(
                [['field' => 'status', 'message' => 'This project is already archived.']],
                'This project is already archived.',
            );
        }

        $this->projects->updateStatus($project->id, Project::STATUS_ARCHIVED);

        $this->logger->info('Project archived', ['actor_id' => $actor->id, 'project_id' => $project->id]);

        return $this->requireProject($project->id);
    }

    /**
     * Bring an archived project back. It returns to `active` rather than to
     * whatever it was before — the previous status is not recorded, and active
     * is the state a team wants when they resume work.
     */
    public function unarchive(User $actor, int $id): Project
    {
        $project = $this->requireProject($id);

        $this->policy->assertCanArchive($actor, $project, $this->members->roleSlugFor($id, $actor->id));

        if (!$project->isArchived()) {
            throw new ValidationException(
                [['field' => 'status', 'message' => 'This project is not archived.']],
                'This project is not archived.',
            );
        }

        $this->projects->updateStatus($project->id, Project::STATUS_ACTIVE);

        $this->logger->info('Project unarchived', ['actor_id' => $actor->id, 'project_id' => $project->id]);

        return $this->requireProject($project->id);
    }

    public function delete(User $actor, int $id): void
    {
        $project = $this->requireProject($id);

        $this->policy->assertCanDelete($actor, $project);

        // Boards and tasks go with the project, in one step and with one
        // shared timestamp - see BoardService::delete for why leaving them
        // live is a problem.
        $deletedAt = gmdate('Y-m-d H:i:s');
        [$boardsDeleted, $tasksDeleted] = $this->tasks->atomically(function () use ($project, $deletedAt): array {
            $this->projects->softDelete($project->id, $deletedAt);

            return [
                $this->boards->softDeleteForProject($project->id, $deletedAt),
                $this->tasks->softDeleteForProject($project->id, $deletedAt),
            ];
        });

        $this->logger->info('Project deleted', [
            'actor_id'       => $actor->id,
            'project_id'     => $project->id,
            'boards_deleted' => $boardsDeleted,
            'tasks_deleted'  => $tasksDeleted,
        ]);
    }

    // ------------------------------------------------------------- members

    /**
     * @return list<array<string, mixed>>
     */
    public function members(User $actor, int $projectId): array
    {
        $project = $this->requireProject($projectId);

        $this->policy->assertCanView($actor, $project, $this->members->roleSlugFor($projectId, $actor->id));

        return array_map(
            static fn ($member): array => $member->toArray(),
            $this->members->forProject($projectId),
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>> The updated member list.
     */
    public function addMember(User $actor, int $projectId, array $data): array
    {
        $project = $this->requireProject($projectId);

        $this->policy->assertCanManageMembers($actor, $project, $this->members->roleSlugFor($projectId, $actor->id));

        $userId = (int) $data['user_id'];
        $user   = $this->users->findById($userId);

        if ($user === null) {
            throw new ValidationException(
                [['field' => 'user_id', 'message' => 'That user could not be found.']],
                'The given data was invalid.',
            );
        }

        if ($this->members->exists($projectId, $userId)) {
            throw new ValidationException(
                [['field' => 'user_id', 'message' => 'That user is already a member of this project.']],
                'The given data was invalid.',
            );
        }

        $role = $this->resolveRole((string) $data['role']);

        $this->members->add($projectId, $userId, $role->id, $actor->id);

        // Board membership follows project membership - see BoardMemberRepository
        // ::addUserToProjectBoards() - so this person is immediately assignable
        // on every board the project already has, not just future ones.
        $this->boardMembers->addUserToProjectBoards($projectId, $userId, $actor->id);

        $this->logger->info('Project member added', [
            'actor_id'   => $actor->id,
            'project_id' => $projectId,
            'user_id'    => $userId,
            'role'       => $role->slug,
        ]);

        return $this->members($actor, $projectId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function updateMemberRole(User $actor, int $projectId, int $userId, string $roleSlug): array
    {
        $project = $this->requireProject($projectId);

        $this->policy->assertCanManageMembers($actor, $project, $this->members->roleSlugFor($projectId, $actor->id));

        if (!$this->members->exists($projectId, $userId)) {
            throw new NotFoundException('That user is not a member of this project.');
        }

        // The owner must keep a role that can actually run the project.
        if ($userId === $project->ownerId && $roleSlug !== Role::MANAGER) {
            throw new ValidationException(
                [['field' => 'role', 'message' => 'The project owner must remain a Manager. Transfer ownership first.']],
                'The given data was invalid.',
            );
        }

        $role = $this->resolveRole($roleSlug);

        $this->members->updateRole($projectId, $userId, $role->id);

        $this->logger->info('Project member role changed', [
            'actor_id'   => $actor->id,
            'project_id' => $projectId,
            'user_id'    => $userId,
            'role'       => $role->slug,
        ]);

        return $this->members($actor, $projectId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function removeMember(User $actor, int $projectId, int $userId): array
    {
        $project = $this->requireProject($projectId);

        $this->policy->assertCanManageMembers($actor, $project, $this->members->roleSlugFor($projectId, $actor->id));

        // Removing the owner would leave the project without anyone guaranteed
        // to be able to manage it.
        if ($userId === $project->ownerId) {
            throw new ValidationException(
                [['field' => 'user_id', 'message' => 'The project owner cannot be removed. Transfer ownership first.']],
                'The given data was invalid.',
            );
        }

        if (!$this->members->exists($projectId, $userId)) {
            throw new NotFoundException('That user is not a member of this project.');
        }

        $this->members->remove($projectId, $userId);

        // Board membership has no foreign key back to project membership (one
        // cannot be expressed across the join through boards), so it is swept
        // by hand here - otherwise someone removed from the project would
        // silently keep working on its boards.
        $boardsAffected = $this->boardMembers->removeUserFromProjectBoards($projectId, $userId);

        // A non-member can no longer be assigned anything here (see
        // TaskService::assertAssigneeIsMember), so their open cards go back
        // to "Unassigned" instead of pointing at someone who can't see them.
        $tasksUnassigned = $this->tasks->unassignOpenTasksInProject($projectId, $userId);

        $this->logger->info('Project member removed', [
            'actor_id'         => $actor->id,
            'project_id'       => $projectId,
            'user_id'          => $userId,
            'boards_affected'  => $boardsAffected,
            'tasks_unassigned' => $tasksUnassigned,
        ]);

        return $this->members($actor, $projectId);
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

    /**
     * Only Admins and the current owner may hand a project to someone else;
     * otherwise the actor is the owner.
     */
    private function resolveOwner(User $actor, mixed $ownerId): User
    {
        if ($ownerId === null || (int) $ownerId === $actor->id) {
            return $actor;
        }

        $owner = $this->users->findById((int) $ownerId);

        if ($owner === null) {
            throw new ValidationException(
                [['field' => 'owner_id', 'message' => 'That user could not be found.']],
                'The given data was invalid.',
            );
        }

        if (!$owner->isActive()) {
            throw new ValidationException(
                [['field' => 'owner_id', 'message' => 'A project owner must be an active user.']],
                'The given data was invalid.',
            );
        }

        return $owner;
    }

    private function resolveRole(string $slug): Role
    {
        $role = $this->roles->findBySlug(strtolower(trim($slug)));

        if ($role === null) {
            throw new ValidationException(
                [['field' => 'role', 'message' => 'That role does not exist.']],
                'The given data was invalid.',
            );
        }

        return $role;
    }

    /** Keys are stored upper-case so TT-1 and tt-1 are never two projects. */
    private function normaliseCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    private function assertCodeAvailable(string $code, ?int $exceptId = null): void
    {
        if ($this->projects->codeTaken($code, $exceptId)) {
            throw new ValidationException(
                [['field' => 'code', 'message' => 'That project key is already in use.']],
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
