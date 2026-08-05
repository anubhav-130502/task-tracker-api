<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\RequestContext;
use App\Middleware\AuthMiddleware;
use App\Services\CommentService;
use App\Validators\CreateCommentRequestValidator;
use App\Validators\UpdateCommentRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Task discussion CRUD and its activity feed.
 *
 * Listing and creation nest under a task (/tasks/{id}/comments), matching
 * every other "creation nests under its parent" endpoint in this API; edit
 * and delete address the comment directly by its own id (/comments/{id}).
 * Open to every authenticated user - CommentPolicy decides per comment (via
 * its task's project, plus authorship for edit/delete) what each caller may do.
 */
final class CommentController extends AbstractController
{
    public function __construct(
        private readonly CommentService $comments,
        private readonly CreateCommentRequestValidator $createValidator,
        private readonly UpdateCommentRequestValidator $updateValidator,
    ) {
    }

    /** GET /api/v1/tasks/{id}/comments — threaded one level deep. */
    public function index(Request $request, Response $response, array $args): Response
    {
        $comments = $this->comments->list(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['comments' => $comments], 'Comments retrieved.');
    }

    /** GET /api/v1/tasks/{id}/activity */
    public function activity(Request $request, Response $response, array $args): Response
    {
        $entries = $this->comments->activity(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['activity' => $entries], 'Activity retrieved.');
    }

    /** POST /api/v1/tasks/{id}/comments */
    public function store(Request $request, Response $response, array $args): Response
    {
        $data    = $this->createValidator->validate($this->body($request));
        $comment = $this->comments->create(
            AuthMiddleware::user($request),
            (int) $args['id'],
            $data,
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->created($response, ['comment' => $comment], 'Comment posted.');
    }

    /** PUT /api/v1/comments/{id} */
    public function update(Request $request, Response $response, array $args): Response
    {
        $data    = $this->updateValidator->validate($this->body($request));
        $comment = $this->comments->update(
            AuthMiddleware::user($request),
            (int) $args['id'],
            $data,
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->ok($response, ['comment' => $comment], 'Comment updated.');
    }

    /** DELETE /api/v1/comments/{id} — soft delete. */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->comments->delete(
            AuthMiddleware::user($request),
            (int) $args['id'],
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->ok($response, [], 'Comment deleted.');
    }
}
