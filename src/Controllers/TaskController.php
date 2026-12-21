<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\RequestContext;
use App\Middleware\AuthMiddleware;
use App\Services\TaskService;
use App\Validators\CreateTaskRequestValidator;
use App\Validators\ListAssignedTasksRequestValidator;
use App\Validators\ListTasksRequestValidator;
use App\Validators\MoveTaskRequestValidator;
use App\Validators\UpdateTaskRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Kanban card CRUD, the drag-and-drop move endpoint, the project-wide
 * searchable/filterable/paginated task list, and attachment uploads.
 *
 * Listing-within-a-board and creation nest under a board (/boards/{id}/tasks),
 * matching how BoardController nests under a project; every other action
 * addresses a task directly by its own id (/tasks/{id}). Open to every
 * authenticated user - TaskPolicy decides per task (via its project) what
 * each caller may do.
 */
final class TaskController extends AbstractController
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly CreateTaskRequestValidator $createValidator,
        private readonly UpdateTaskRequestValidator $updateValidator,
        private readonly MoveTaskRequestValidator $moveValidator,
        private readonly ListTasksRequestValidator $listValidator,
        private readonly ListAssignedTasksRequestValidator $assignedValidator,
    ) {
    }

    /** GET /api/v1/boards/{id}/tasks — every open card of one board, unpaginated (the Kanban board's data source). */
    public function index(Request $request, Response $response, array $args): Response
    {
        // ?include_old_done=1 also returns cards completed more than
        // TaskRepository::BOARD_DONE_VISIBLE_DAYS ago (hidden by default).
        $includeOldDone = filter_var($request->getQueryParams()['include_old_done'] ?? false, FILTER_VALIDATE_BOOL);

        $tasks = $this->tasks->list(AuthMiddleware::user($request), (int) $args['id'], $includeOldDone);

        // A fingerprint of the board's state. The board polls with
        // ?version=<the one it has>, and while nothing changed gets just
        // {unchanged: true} back instead of every card again. (A query
        // parameter rather than ETag/If-None-Match, so no CORS header has to
        // be allowed or exposed for it.)
        // The columns are part of it, so a renamed, added or reordered column
        // reaches open boards too.
        $version = substr(hash('sha256', json_encode([$tasks, $this->tasks->workflowOf((int) $args['id'])], JSON_THROW_ON_ERROR)), 0, 32);

        if (($request->getQueryParams()['version'] ?? null) === $version) {
            return $this->ok($response, ['unchanged' => true, 'version' => $version], 'No changes.');
        }

        return $this->ok($response, ['tasks' => $tasks, 'version' => $version], 'Tasks retrieved.');
    }

    /**
     * GET /api/v1/projects/{id}/tasks — the "all issues" view.
     * Supports search, filters, sorting and pagination.
     */
    public function forProject(Request $request, Response $response, array $args): Response
    {
        $query  = $this->listValidator->validate($this->query($request));
        $result = $this->tasks->paginate(AuthMiddleware::user($request), (int) $args['id'], $query);

        return $this->ok($response, $result, 'Tasks retrieved.');
    }

    /** GET /api/v1/tasks — one person's tasks (yours by default) across every project you can see. */
    public function assigned(Request $request, Response $response): Response
    {
        $query = $this->assignedValidator->validate($this->query($request));

        return $this->ok($response, $this->tasks->assigned(AuthMiddleware::user($request), $query), 'Tasks retrieved.');
    }

    /** GET /api/v1/tasks/assignees — the people that list can be filtered to. */
    public function assignees(Request $request, Response $response): Response
    {
        return $this->ok(
            $response,
            ['assignees' => $this->tasks->assignees(AuthMiddleware::user($request))],
            'Assignees retrieved.',
        );
    }

    /** GET /api/v1/tasks/{id} — full detail, including labels and attachments. */
    public function show(Request $request, Response $response, array $args): Response
    {
        $task = $this->tasks->show(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['task' => $task], 'Task retrieved.');
    }

    /** GET /api/v1/tasks/key/{key} - one task by its key ("TT-12"), for the standalone issue page. */
    public function showByKey(Request $request, Response $response, array $args): Response
    {
        $task = $this->tasks->showByKey(AuthMiddleware::user($request), (string) $args['key']);

        return $this->ok($response, ['task' => $task], 'Task retrieved.');
    }

    /** POST /api/v1/boards/{id}/tasks */
    public function store(Request $request, Response $response, array $args): Response
    {
        $data  = $this->createValidator->validate($this->body($request));
        $actor = AuthMiddleware::user($request);
        $task  = $this->tasks->create(
            $actor,
            (int) $args['id'],
            $data,
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->created($response, ['task' => $this->tasks->show($actor, $task->id)], 'Task created.');
    }

    /** PUT or PATCH /api/v1/tasks/{id} - partial: fields left out keep their value. */
    public function update(Request $request, Response $response, array $args): Response
    {
        $data  = $this->updateValidator->validate($this->body($request));
        $actor = AuthMiddleware::user($request);
        $task  = $this->tasks->update(
            $actor,
            (int) $args['id'],
            $data,
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->ok($response, ['task' => $this->tasks->show($actor, $task->id)], 'Task updated.');
    }

    /** PATCH /api/v1/tasks/{id}/move — drag-and-drop between columns. */
    public function move(Request $request, Response $response, array $args): Response
    {
        $data  = $this->moveValidator->validate($this->body($request));
        $actor = AuthMiddleware::user($request);
        $task  = $this->tasks->move(
            $actor,
            (int) $args['id'],
            $data,
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->ok($response, ['task' => $this->tasks->show($actor, $task->id)], 'Task moved.');
    }

    /** DELETE /api/v1/tasks/{id} — soft delete. */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->tasks->delete(
            AuthMiddleware::user($request),
            (int) $args['id'],
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->ok($response, [], 'Task deleted.');
    }

    /** POST /api/v1/tasks/{id}/attachments — multipart upload, field name "file". */
    public function uploadAttachment(Request $request, Response $response, array $args): Response
    {
        $files = $request->getUploadedFiles();
        $file  = $files['file'] ?? null;

        if ($file === null) {
            return $this->failure($response, 'The given data was invalid.', [
                ['field' => 'file', 'message' => 'A file is required.'],
            ], 422);
        }

        $attachment = $this->tasks->uploadAttachment(
            AuthMiddleware::user($request),
            (int) $args['id'],
            $file,
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->created($response, ['attachment' => $attachment->toArray()], 'Attachment uploaded.');
    }
}
