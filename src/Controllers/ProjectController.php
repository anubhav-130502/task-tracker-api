<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\ProjectService;
use App\Validators\CreateProjectRequestValidator;
use App\Validators\ListProjectsRequestValidator;
use App\Validators\ProjectMemberRequestValidator;
use App\Validators\UpdateProjectMemberRequestValidator;
use App\Validators\UpdateProjectRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Project CRUD and membership.
 *
 * These routes are open to every authenticated user: what a caller can see and
 * change is decided per project by ProjectPolicy, not by their global role.
 */
final class ProjectController extends AbstractController
{
    public function __construct(
        private readonly ProjectService $projects,
        private readonly ListProjectsRequestValidator $listValidator,
        private readonly CreateProjectRequestValidator $createValidator,
        private readonly UpdateProjectRequestValidator $updateValidator,
        private readonly ProjectMemberRequestValidator $addMemberValidator,
        private readonly UpdateProjectMemberRequestValidator $updateMemberValidator,
    ) {
    }

    /** GET /api/v1/projects */
    public function index(Request $request, Response $response): Response
    {
        $query  = $this->listValidator->validate($this->query($request));
        $result = $this->projects->list(AuthMiddleware::user($request), $query);

        return $this->ok($response, $result, 'Projects retrieved.');
    }

    /** GET /api/v1/projects/{id} — includes the member list. */
    public function show(Request $request, Response $response, array $args): Response
    {
        $project = $this->projects->show(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['project' => $project], 'Project retrieved.');
    }

    /** POST /api/v1/projects */
    public function store(Request $request, Response $response): Response
    {
        $data    = $this->createValidator->validate($this->body($request));
        $project = $this->projects->create(AuthMiddleware::user($request), $data);

        return $this->created($response, ['project' => $project->toArray()], 'Project created.');
    }

    /** PUT /api/v1/projects/{id} */
    public function update(Request $request, Response $response, array $args): Response
    {
        $data    = $this->updateValidator->validate($this->body($request));
        $project = $this->projects->update(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->ok($response, ['project' => $project->toArray()], 'Project updated.');
    }

    /** DELETE /api/v1/projects/{id} — soft delete. */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->projects->delete(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, [], 'Project deleted.');
    }

    /** PATCH /api/v1/projects/{id}/archive */
    public function archive(Request $request, Response $response, array $args): Response
    {
        $project = $this->projects->archive(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['project' => $project->toArray()], 'Project archived.');
    }

    /** PATCH /api/v1/projects/{id}/unarchive */
    public function unarchive(Request $request, Response $response, array $args): Response
    {
        $project = $this->projects->unarchive(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['project' => $project->toArray()], 'Project restored to active.');
    }

    // ------------------------------------------------------------- members

    /** GET /api/v1/projects/{id}/members */
    public function members(Request $request, Response $response, array $args): Response
    {
        $members = $this->projects->members(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['members' => $members], 'Members retrieved.');
    }

    /** POST /api/v1/projects/{id}/members */
    public function addMember(Request $request, Response $response, array $args): Response
    {
        $data    = $this->addMemberValidator->validate($this->body($request));
        $members = $this->projects->addMember(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->created($response, ['members' => $members], 'Member added.');
    }

    /** PUT /api/v1/projects/{id}/members/{userId} */
    public function updateMember(Request $request, Response $response, array $args): Response
    {
        $data = $this->updateMemberValidator->validate($this->body($request));

        $members = $this->projects->updateMemberRole(
            AuthMiddleware::user($request),
            (int) $args['id'],
            (int) $args['userId'],
            (string) $data['role'],
        );

        return $this->ok($response, ['members' => $members], 'Member role updated.');
    }

    /** DELETE /api/v1/projects/{id}/members/{userId} */
    public function removeMember(Request $request, Response $response, array $args): Response
    {
        $members = $this->projects->removeMember(
            AuthMiddleware::user($request),
            (int) $args['id'],
            (int) $args['userId'],
        );

        return $this->ok($response, ['members' => $members], 'Member removed.');
    }
}
