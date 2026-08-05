<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Paginator;
use App\Middleware\AuthMiddleware;
use App\Services\SearchService;
use App\Validators\SearchRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Global Search. One route, two shapes: a "category=all" (or omitted) quick
 * preview for the topbar dropdown, and a per-category paginated result set
 * for the full /search results page — see SearchService for why there is no
 * separate route per category.
 */
final class SearchController extends AbstractController
{
    public function __construct(
        private readonly SearchService $search,
        private readonly SearchRequestValidator $validator,
    ) {
    }

    /** GET /api/v1/search */
    public function index(Request $request, Response $response): Response
    {
        $query    = $this->validator->validate($this->query($request));
        $actor    = AuthMiddleware::user($request);
        $term     = trim((string) $query['q']);
        $category = (string) ($query['category'] ?? 'all');

        if ($category === 'all') {
            $data = $this->search->quick($actor, $term);
            $data['categories'] = $this->search->availableCategories($actor);

            return $this->ok($response, $data, 'Search results retrieved.');
        }

        $page    = Paginator::page($query['page'] ?? 1);
        $perPage = Paginator::perPage($query['per_page'] ?? 20);

        $data = $this->search->category($actor, $category, $term, $page, $perPage);

        return $this->ok($response, $data, 'Search results retrieved.');
    }
}
