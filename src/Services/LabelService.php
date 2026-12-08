<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use App\Repositories\LabelRepository;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use Psr\Log\LoggerInterface;

/**
 * Project-scoped tag administration.
 *
 * Creating a label is treated the same as creating a task (TaskPolicy): any
 * project member may do it, not just a manager - tagging work is everyday
 * activity, not project administration. There is deliberately no
 * update/delete here yet - renaming or retiring a label is a larger surface
 * (existing task_labels rows, colour repicking) left for a later milestone;
 * this exists so the task form has something to attach.
 */
final class LabelService extends AbstractService
{
    public function __construct(
        private readonly LabelRepository $labels,
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $projectMembers,
        private readonly ProjectPolicy $policy,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(User $actor, int $projectId): array
    {
        $project = $this->requireProject($projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        return array_map(static fn (Label $label): array => $label->toArray(), $this->labels->forProject($projectId));
    }

    /**
     * @param array<string, mixed> $data Already validated by CreateLabelRequestValidator.
     */
    public function create(User $actor, int $projectId, array $data): Label
    {
        $project = $this->requireProject($projectId);
        $role    = $this->projectRoleOf($project, $actor);

        if (!$this->policy->canView($actor, $project, $role)) {
            throw new ForbiddenException('You do not have permission to create labels in this project.');
        }

        $this->policy->assertNotArchived($project);

        $name = trim((string) $data['name']);

        if ($this->labels->nameTaken($projectId, $name)) {
            throw new ValidationException(
                [['field' => 'name', 'message' => 'A label with that name already exists in this project.']],
                'The given data was invalid.',
            );
        }

        $id = $this->labels->create([
            'project_id'  => $projectId,
            'name'        => $name,
            'slug'        => $this->uniqueSlug($projectId, $name),
            'color'       => $data['color'] ?? '#64748B',
            'description' => $this->nullable($data['description'] ?? null),
            'created_by'  => $actor->id,
        ]);

        $this->logger->info('Label created', ['actor_id' => $actor->id, 'project_id' => $projectId, 'label_id' => $id]);

        $label = $this->labels->findById($id);

        if ($label === null) {
            throw new NotFoundException('That label could not be found.');
        }

        return $label;
    }

    private function requireProject(int $id): Project
    {
        $project = $this->projects->findById($id);

        if ($project === null) {
            throw new NotFoundException('That project could not be found.');
        }

        return $project;
    }

    private function projectRoleOf(Project $project, User $actor): ?string
    {
        return $this->projectMembers->roleSlugFor($project->id, $actor->id);
    }

    private function nullable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * uq_labels_project_slug_active is on `slug`, not `name` - two
     * differently-named labels can collide once slugified ("Bug!" / "Bug?"),
     * so a numeric suffix is appended rather than letting the insert fail.
     */
    private function uniqueSlug(int $projectId, string $name): string
    {
        $base = trim(strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $name)), '-');
        $base = $base === '' ? 'label' : $base;

        $slug    = $base;
        $suffix  = 2;

        while ($this->labels->slugTaken($projectId, $slug)) {
            $slug = $base . '-' . $suffix;
            $suffix++;
        }

        return $slug;
    }
}
