<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\BoardColumnService;
use App\Validators\CreateBoardStatusRequestValidator;
use App\Validators\ReorderBoardStatusesRequestValidator;
use App\Validators\UpdateBoardStatusRequestValidator;
use App\Validators\UpdateBoardTransitionsRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A board's own columns (/boards/{id}/statuses). Every action answers with
 * the board's complete, updated column list.
 */
final class BoardColumnController extends AbstractController
{
    public function __construct(
        private readonly BoardColumnService $columns,
        private readonly CreateBoardStatusRequestValidator $createValidator,
        private readonly UpdateBoardStatusRequestValidator $updateValidator,
        private readonly ReorderBoardStatusesRequestValidator $reorderValidator,
        private readonly UpdateBoardTransitionsRequestValidator $transitionsValidator,
    ) {
    }

    /** POST /api/v1/boards/{id}/statuses */
    public function store(Request $request, Response $response, array $args): Response
    {
        $data     = $this->createValidator->validate($this->body($request));
        $statuses = $this->columns->create(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->created($response, ['statuses' => $statuses], 'Column added.');
    }

    /** PATCH|PUT /api/v1/boards/{id}/statuses/{statusId} */
    public function update(Request $request, Response $response, array $args): Response
    {
        $data     = $this->updateValidator->validate($this->body($request));
        $statuses = $this->columns->update(AuthMiddleware::user($request), (int) $args['id'], (int) $args['statusId'], $data);

        return $this->ok($response, ['statuses' => $statuses], 'Column updated.');
    }

    /** PUT /api/v1/boards/{id}/statuses/order */
    public function reorder(Request $request, Response $response, array $args): Response
    {
        $data     = $this->reorderValidator->validate($this->body($request));
        $statuses = $this->columns->reorder(AuthMiddleware::user($request), (int) $args['id'], (array) $data['status_ids']);

        return $this->ok($response, ['statuses' => $statuses], 'Columns reordered.');
    }

    /** PUT /api/v1/boards/{id}/transitions - replace the board's workflow. */
    public function transitions(Request $request, Response $response, array $args): Response
    {
        $data        = $this->transitionsValidator->validate($this->body($request));
        $transitions = $this->columns->setTransitions(
            AuthMiddleware::user($request),
            (int) $args['id'],
            array_values(array_filter((array) ($data['transitions'] ?? []), 'is_array')),
        );

        return $this->ok($response, ['transitions' => $transitions], 'Workflow updated.');
    }

    /** DELETE /api/v1/boards/{id}/statuses/{statusId}?move_to={otherStatusId} */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $moveTo   = $request->getQueryParams()['move_to'] ?? null;
        $statuses = $this->columns->delete(
            AuthMiddleware::user($request),
            (int) $args['id'],
            (int) $args['statusId'],
            $moveTo === null || $moveTo === '' ? null : (int) $moveTo,
        );

        return $this->ok($response, ['statuses' => $statuses], 'Column deleted.');
    }
}
