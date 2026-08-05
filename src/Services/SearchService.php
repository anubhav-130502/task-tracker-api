<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\Paginator;
use App\Models\Role;
use App\Models\User;
use App\Repositories\SearchRepository;

/**
 * Global Search across projects, tasks, users, comments and labels.
 *
 * No dedicated policy class: every category either reuses
 * ProjectPolicy::visibilityScope() (projects/tasks/comments/labels — a hit
 * can only ever come from a project the caller may already see) or is gated
 * by the same role check as the /users route (isUserSearchAllowed) — nothing
 * here needs a rule of its own.
 */
final class SearchService extends AbstractService
{
    /** Rows per category in the "as you type" quick preview. */
    private const QUICK_LIMIT = 5;

    private const CATEGORIES = ['projects', 'tasks', 'users', 'comments', 'labels'];

    public function __construct(
        private readonly SearchRepository $search,
        private readonly ProjectPolicy $projectPolicy,
    ) {
    }

    /**
     * A small preview per category plus its total count, for the topbar's
     * live dropdown — one request per keystroke, so every category is capped
     * at QUICK_LIMIT rather than paginated.
     *
     * @return array<string, mixed>
     */
    public function quick(User $actor, string $term): array
    {
        $scope = $this->projectPolicy->visibilityScope($actor);

        $results = [
            'projects' => $this->search->projects($scope, $term, 1, self::QUICK_LIMIT),
            'tasks'    => $this->search->tasks($scope, $term, 1, self::QUICK_LIMIT),
            'comments' => $this->search->comments($scope, $term, 1, self::QUICK_LIMIT),
            'labels'   => $this->search->labels($scope, $term, 1, self::QUICK_LIMIT),
        ];

        if ($this->isUserSearchAllowed($actor)) {
            $results['users'] = $this->search->users($term, 1, self::QUICK_LIMIT);
        }

        return [
            'query'   => $term,
            'results' => $results,
        ];
    }

    /**
     * The full, paginated result set for one category — what the "N more
     * results" link in the quick preview, or a direct /search?category=...
     * visit, lands on.
     *
     * @return array<string, mixed>
     */
    public function category(User $actor, string $category, string $term, int $page, int $perPage): array
    {
        if ($category === 'users' && !$this->isUserSearchAllowed($actor)) {
            $category = 'projects';
        }

        $scope = $this->projectPolicy->visibilityScope($actor);

        $result = match ($category) {
            'tasks'    => $this->search->tasks($scope, $term, $page, $perPage),
            'users'    => $this->search->users($term, $page, $perPage),
            'comments' => $this->search->comments($scope, $term, $page, $perPage),
            'labels'   => $this->search->labels($scope, $term, $page, $perPage),
            default    => $this->search->projects($scope, $term, $page, $perPage),
        };

        return [
            'query'    => $term,
            'category' => $category,
        ] + Paginator::result($result['items'], $result['total'], $page, $perPage);
    }

    /**
     * @return list<string> Categories this actor may search, in display order.
     */
    public function availableCategories(User $actor): array
    {
        return array_values(array_filter(
            self::CATEGORIES,
            fn (string $category): bool => $category !== 'users' || $this->isUserSearchAllowed($actor),
        ));
    }

    /**
     * Mirrors the RoleMiddleware::allow('admin', 'manager') gate on GET
     * /api/v1/users — a search hit is still a way to browse the user list,
     * so it needs the same permission.
     */
    private function isUserSearchAllowed(User $actor): bool
    {
        return $actor->hasRole(Role::ADMIN, Role::MANAGER);
    }
}
