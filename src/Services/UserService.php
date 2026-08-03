<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Helpers\Paginator;
use App\Helpers\Uuid;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PasswordResetRepository;
use App\Repositories\RefreshTokenRepository;
use App\Repositories\RoleRepository;
use App\Repositories\UserRepository;
use Psr\Log\LoggerInterface;

/**
 * User administration.
 *
 * Every method takes the acting user as its first argument and runs the policy
 * before touching data — authorisation is not something a controller can forget
 * to do here.
 */
final class UserService extends AbstractService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly RoleRepository $roles,
        private readonly RefreshTokenRepository $refreshTokens,
        private readonly PasswordResetRepository $passwordResets,
        private readonly PasswordService $passwords,
        private readonly UserPolicy $policy,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $query Validated query-string parameters.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int|null>}
     */
    public function list(User $actor, array $query): array
    {
        $this->policy->assertCanList($actor);

        $showDeleted = filter_var($query['deleted'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($showDeleted) {
            $this->policy->assertCanViewDeleted($actor);
        }

        $page    = Paginator::page($query['page'] ?? 1);
        $perPage = Paginator::perPage($query['per_page'] ?? Paginator::DEFAULT_PER_PAGE);

        $result = $this->users->paginate(
            filters: [
                'search'  => $query['search'] ?? null,
                'role'    => $query['role'] ?? null,
                'status'  => $query['status'] ?? null,
                'deleted' => $showDeleted,
            ],
            page: $page,
            perPage: $perPage,
            sort: (string) ($query['sort'] ?? 'created_at'),
            direction: (string) ($query['direction'] ?? 'desc'),
        );

        return Paginator::result(
            array_map(static fn (User $user): array => $user->toArray(), $result['items']),
            $result['total'],
            $page,
            $perPage,
        );
    }

    public function find(User $actor, int $id): User
    {
        $user = $this->users->findByIdWithTrashed($id);

        if ($user === null) {
            throw new NotFoundException('That user could not be found.');
        }

        $this->policy->assertCanView($actor, $user);

        return $user;
    }

    /**
     * @param array<string, mixed> $data Already validated by CreateUserRequestValidator.
     */
    public function create(User $actor, array $data): User
    {
        $role = $this->resolveRole((string) $data['role']);

        $this->policy->assertCanCreate($actor, $role);
        $this->assertEmailAvailable((string) $data['email']);

        $id = $this->users->create([
            'uuid'          => Uuid::v4(),
            'role_id'       => $role->id,
            'first_name'    => trim((string) $data['first_name']),
            'last_name'     => trim((string) $data['last_name']),
            'email'         => strtolower(trim((string) $data['email'])),
            'password_hash' => $this->passwords->hash((string) $data['password']),
            'job_title'     => $this->nullable($data['job_title'] ?? null),
            'timezone'      => (string) ($data['timezone'] ?? 'UTC'),
            'status'        => (string) ($data['status'] ?? User::STATUS_ACTIVE),
        ]);

        $this->logger->info('User created', ['actor_id' => $actor->id, 'user_id' => $id, 'role' => $role->slug]);

        return $this->requireUser($id);
    }

    /**
     * @param array<string, mixed> $data Already validated by UpdateUserRequestValidator.
     */
    public function update(User $actor, int $id, array $data): User
    {
        $target  = $this->requireUser($id);
        $newRole = isset($data['role']) ? $this->resolveRole((string) $data['role']) : null;

        $this->policy->assertCanUpdate($actor, $target, $newRole);

        // Demoting the last active Admin would lock everyone out.
        if ($newRole !== null && $target->hasRole(Role::ADMIN) && $newRole->slug !== Role::ADMIN) {
            $this->policy->assertNotRemovingLastAdmin($this->users->countActiveAdmins($target->id));
        }

        $attributes = [];

        foreach (['first_name', 'last_name', 'job_title', 'timezone'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $this->nullable($data[$field]);
            }
        }

        if (array_key_exists('email', $data)) {
            $email = strtolower(trim((string) $data['email']));

            if ($email !== $target->email) {
                $this->assertEmailAvailable($email, $target->id);
                $attributes['email'] = $email;
            }
        }

        if ($newRole !== null) {
            $attributes['role_id'] = $newRole->id;
        }

        $this->users->update($target->id, $attributes);

        $this->logger->info('User updated', [
            'actor_id' => $actor->id,
            'user_id'  => $target->id,
            'fields'   => array_keys($attributes),
        ]);

        return $this->requireUser($target->id);
    }

    /**
     * Suspend an account. Sessions are revoked immediately — a deactivated user
     * must not keep working until their access token happens to expire.
     */
    public function deactivate(User $actor, int $id): User
    {
        $target = $this->requireUser($id);

        $this->policy->assertCanChangeStatus($actor, $target, User::STATUS_SUSPENDED);

        if ($target->hasRole(Role::ADMIN)) {
            $this->policy->assertNotRemovingLastAdmin($this->users->countActiveAdmins($target->id));
        }

        $this->users->updateStatus($target->id, User::STATUS_SUSPENDED);
        $revoked = $this->refreshTokens->revokeAllForUser($target->id);

        $this->logger->info('User deactivated', [
            'actor_id'         => $actor->id,
            'user_id'          => $target->id,
            'sessions_revoked' => $revoked,
        ]);

        return $this->requireUser($target->id);
    }

    public function activate(User $actor, int $id): User
    {
        $target = $this->requireUser($id);

        $this->policy->assertCanChangeStatus($actor, $target, User::STATUS_ACTIVE);

        $this->users->updateStatus($target->id, User::STATUS_ACTIVE);

        $this->logger->info('User activated', ['actor_id' => $actor->id, 'user_id' => $target->id]);

        return $this->requireUser($target->id);
    }

    /**
     * Soft delete. The row stays for referential integrity — tasks and comments
     * keep their author — but the account disappears from every listing and can
     * no longer authenticate.
     */
    public function delete(User $actor, int $id): void
    {
        $target = $this->requireUser($id);

        $this->policy->assertCanDelete($actor, $target);

        if ($target->hasRole(Role::ADMIN)) {
            $this->policy->assertNotRemovingLastAdmin($this->users->countActiveAdmins($target->id));
        }

        $this->users->softDelete($target->id);
        $revoked = $this->refreshTokens->revokeAllForUser($target->id);

        $this->logger->info('User deleted', [
            'actor_id'         => $actor->id,
            'user_id'          => $target->id,
            'sessions_revoked' => $revoked,
        ]);
    }

    public function restore(User $actor, int $id): User
    {
        $target = $this->users->findByIdWithTrashed($id);

        if ($target === null) {
            throw new NotFoundException('That user could not be found.');
        }

        $this->policy->assertCanDelete($actor, $target);

        // The address may have been reused while this account was deleted.
        if ($this->users->emailTaken($target->email, $target->id)) {
            throw new ValidationException(
                [['field' => 'email', 'message' => 'Another active account now uses that email address.']],
                'This user cannot be restored.',
            );
        }

        $this->users->restore($target->id);

        $this->logger->info('User restored', ['actor_id' => $actor->id, 'user_id' => $target->id]);

        return $this->requireUser($target->id);
    }

    /**
     * Administrative password reset: set a new password on someone else's
     * account. Every session is revoked and any outstanding self-service reset
     * link is invalidated.
     */
    public function resetPassword(User $actor, int $id, string $newPassword): User
    {
        $target = $this->requireUser($id);

        $this->policy->assertCanResetPassword($actor, $target);

        $this->users->updatePasswordHash($target->id, $this->passwords->hash($newPassword));
        $this->passwordResets->invalidateAllForUser($target->id);
        $revoked = $this->refreshTokens->revokeAllForUser($target->id);

        $this->logger->info('Password reset by administrator', [
            'actor_id'         => $actor->id,
            'user_id'          => $target->id,
            'sessions_revoked' => $revoked,
        ]);

        return $target;
    }

    private function requireUser(int $id): User
    {
        $user = $this->users->findById($id);

        if ($user === null) {
            throw new NotFoundException('That user could not be found.');
        }

        return $user;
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

    private function assertEmailAvailable(string $email, ?int $exceptId = null): void
    {
        if ($this->users->emailTaken(strtolower(trim($email)), $exceptId)) {
            throw new ValidationException(
                [['field' => 'email', 'message' => 'That email address is already in use.']],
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
