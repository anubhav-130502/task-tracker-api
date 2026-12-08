<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\RequestContext;
use App\Middleware\AuthMiddleware;
use App\Services\TaskBulkService;
use App\Services\TaskLinkService;
use App\Services\TaskWatcherService;
use App\Validators\BulkTaskRequestValidator;
use App\Validators\CreateTaskLinkRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * What connects issues and people beyond the card itself: links between
 * issues, watchers, and bulk changes across many issues.
 */
final class TaskCollaborationController extends AbstractController
{
    public function __construct(
        private readonly TaskLinkService $links,
        private readonly TaskWatcherService $watchers,
        private readonly TaskBulkService $bulk,
        private readonly CreateTaskLinkRequestValidator $linkValidator,
        private readonly BulkTaskRequestValidator $bulkValidator,
    ) {
    }

    /** GET /api/v1/tasks/{id}/links */
    public function links(Request $request, Response $response, array $args): Response
    {
        $links = $this->links->list(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['links' => $links], 'Links retrieved.');
    }

    /** POST /api/v1/tasks/{id}/links */
    public function addLink(Request $request, Response $response, array $args): Response
    {
        $data  = $this->linkValidator->validate($this->body($request));
        $links = $this->links->create(
            AuthMiddleware::user($request),
            (int) $args['id'],
            $data,
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->created($response, ['links' => $links], 'Link added.');
    }

    /** DELETE /api/v1/task-links/{id} */
    public function removeLink(Request $request, Response $response, array $args): Response
    {
        $this->links->delete(
            AuthMiddleware::user($request),
            (int) $args['id'],
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->noContent($response, 'Link removed.');
    }

    /** GET /api/v1/tasks/{id}/watchers */
    public function watchers(Request $request, Response $response, array $args): Response
    {
        return $this->ok($response, $this->watchers->list(AuthMiddleware::user($request), (int) $args['id']), 'Watchers retrieved.');
    }

    /** POST /api/v1/tasks/{id}/watch */
    public function watch(Request $request, Response $response, array $args): Response
    {
        return $this->ok($response, $this->watchers->watch(AuthMiddleware::user($request), (int) $args['id']), 'You are watching this issue.');
    }

    /** DELETE /api/v1/tasks/{id}/watch */
    public function unwatch(Request $request, Response $response, array $args): Response
    {
        return $this->ok($response, $this->watchers->unwatch(AuthMiddleware::user($request), (int) $args['id']), 'You stopped watching this issue.');
    }

    /** POST /api/v1/projects/{id}/tasks/bulk */
    public function bulk(Request $request, Response $response, array $args): Response
    {
        $data   = $this->bulkValidator->validate($this->body($request));
        $result = $this->bulk->apply(
            AuthMiddleware::user($request),
            (int) $args['id'],
            $data,
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        $message = sprintf('%d changed, %d not.', count($result['succeeded']), count($result['failed']));

        return $this->ok($response, $result, $message);
    }
}
