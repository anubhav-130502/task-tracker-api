<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\PlanningService;
use App\Validators\CompleteSprintRequestValidator;
use App\Validators\SprintRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Sprints, the backlog, burndown and velocity, and the project's epics.
 */
final class PlanningController extends AbstractController
{
    public function __construct(
        private readonly PlanningService $planning,
        private readonly SprintRequestValidator $sprintValidator,
        private readonly CompleteSprintRequestValidator $completeValidator,
    ) {
    }

    /** GET /api/v1/boards/{id}/backlog */
    public function backlog(Request $request, Response $response, array $args): Response
    {
        return $this->ok($response, $this->planning->backlog(AuthMiddleware::user($request), (int) $args['id']), 'Backlog retrieved.');
    }

    /** GET /api/v1/boards/{id}/velocity */
    public function velocity(Request $request, Response $response, array $args): Response
    {
        return $this->ok($response, $this->planning->velocity(AuthMiddleware::user($request), (int) $args['id']), 'Velocity retrieved.');
    }

    /** GET /api/v1/boards/{id}/sprints - unfinished sprints, running first. */
    public function index(Request $request, Response $response, array $args): Response
    {
        return $this->ok($response, ['sprints' => $this->planning->openSprints(AuthMiddleware::user($request), (int) $args['id'])], 'Sprints retrieved.');
    }

    /** POST /api/v1/boards/{id}/sprints */
    public function store(Request $request, Response $response, array $args): Response
    {
        $sprint = $this->planning->create(AuthMiddleware::user($request), (int) $args['id'], $this->sprintValidator->validate($this->body($request)));

        return $this->created($response, ['sprint' => $sprint], 'Sprint created.');
    }

    /** PATCH /api/v1/sprints/{id} */
    public function update(Request $request, Response $response, array $args): Response
    {
        $sprint = $this->planning->update(AuthMiddleware::user($request), (int) $args['id'], $this->sprintValidator->validate($this->body($request)));

        return $this->ok($response, ['sprint' => $sprint], 'Sprint updated.');
    }

    /** POST /api/v1/sprints/{id}/start */
    public function start(Request $request, Response $response, array $args): Response
    {
        $sprint = $this->planning->start(AuthMiddleware::user($request), (int) $args['id'], $this->sprintValidator->validate($this->body($request)));

        return $this->ok($response, ['sprint' => $sprint], 'Sprint started.');
    }

    /** POST /api/v1/sprints/{id}/complete */
    public function complete(Request $request, Response $response, array $args): Response
    {
        $sprint = $this->planning->complete(AuthMiddleware::user($request), (int) $args['id'], $this->completeValidator->validate($this->body($request)));

        return $this->ok($response, ['sprint' => $sprint], 'Sprint completed.');
    }

    /** DELETE /api/v1/sprints/{id} */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->planning->delete(AuthMiddleware::user($request), (int) $args['id']);

        return $this->noContent($response, 'Sprint deleted.');
    }

    /** GET /api/v1/sprints/{id}/report */
    public function report(Request $request, Response $response, array $args): Response
    {
        return $this->ok($response, $this->planning->report(AuthMiddleware::user($request), (int) $args['id']), 'Burndown retrieved.');
    }

    /** GET /api/v1/projects/{id}/epics */
    public function epics(Request $request, Response $response, array $args): Response
    {
        return $this->ok($response, ['epics' => $this->planning->epics(AuthMiddleware::user($request), (int) $args['id'])], 'Epics retrieved.');
    }
}
