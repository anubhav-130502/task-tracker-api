<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\BoardService;
use App\Validators\BoardMemberRequestValidator;
use App\Validators\CreateBoardRequestValidator;
use App\Validators\UpdateBoardRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Board CRUD, settings and membership.
 *
 * Listing and creation nest under a project (/projects/{id}/boards) since a
 * board only ever makes sense in that context; every other action addresses
 * a board directly by its own id (/boards/{id}), matching how a client that
 * already has a board loaded (e.g. a Kanban screen) would reference it.
 *
 * These routes are open to every authenticated user: what a caller can see and
 * change is decided per board by BoardPolicy, not by their global role.
 */
final class BoardController extends AbstractController
{
    public function __construct(
        private readonly BoardService $boards,
        private readonly CreateBoardRequestValidator $createValidator,
        private readonly UpdateBoardRequestValidator $updateValidator,
        private readonly BoardMemberRequestValidator $memberValidator,
    ) {
    }

    /** GET /api/v1/projects/{id}/boards */
    public function index(Request $request, Response $response, array $args): Response
    {
        $boards = $this->boards->list(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['boards' => $boards], 'Boards retrieved.');
    }

    /** POST /api/v1/projects/{id}/boards */
    public function store(Request $request, Response $response, array $args): Response
    {
        $data  = $this->createValidator->validate($this->body($request));
        $board = $this->boards->create(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->created($response, ['board' => $board->toArray()], 'Board created.');
    }

    /** GET /api/v1/boards/{id} — includes members and columns. */
    public function show(Request $request, Response $response, array $args): Response
    {
        $board = $this->boards->show(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['board' => $board], 'Board retrieved.');
    }

    /** PUT /api/v1/boards/{id} — edit / board settings. */
    public function update(Request $request, Response $response, array $args): Response
    {
        $data  = $this->updateValidator->validate($this->body($request));
        $board = $this->boards->update(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->ok($response, ['board' => $board->toArray()], 'Board updated.');
    }

    /** DELETE /api/v1/boards/{id} — soft delete. */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->boards->delete(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, [], 'Board deleted.');
    }

    /** PATCH /api/v1/boards/{id}/set-default */
    public function setDefault(Request $request, Response $response, array $args): Response
    {
        $board = $this->boards->setDefault(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['board' => $board->toArray()], 'Default board updated.');
    }

    // ------------------------------------------------------------- members

    /** GET /api/v1/boards/{id}/members */
    public function members(Request $request, Response $response, array $args): Response
    {
        $members = $this->boards->members(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['members' => $members], 'Members retrieved.');
    }

    /** POST /api/v1/boards/{id}/members */
    public function addMember(Request $request, Response $response, array $args): Response
    {
        $data    = $this->memberValidator->validate($this->body($request));
        $members = $this->boards->addMember(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->created($response, ['members' => $members], 'Member added.');
    }

    /** DELETE /api/v1/boards/{id}/members/{userId} */
    public function removeMember(Request $request, Response $response, array $args): Response
    {
        $members = $this->boards->removeMember(
            AuthMiddleware::user($request),
            (int) $args['id'],
            (int) $args['userId'],
        );

        return $this->ok($response, ['members' => $members], 'Member removed.');
    }
}
