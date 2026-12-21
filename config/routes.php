<?php

declare(strict_types=1);

use App\Controllers\AttachmentController;
use App\Controllers\AuthController;
use App\Controllers\BoardColumnController;
use App\Controllers\BoardController;
use App\Controllers\CommentController;
use App\Controllers\DashboardController;
use App\Controllers\HealthController;
use App\Controllers\IndexController;
use App\Controllers\LabelController;
use App\Controllers\NotificationController;
use App\Controllers\PasswordController;
use App\Controllers\PermissionController;
use App\Controllers\PriorityController;
use App\Controllers\ProjectController;
use App\Controllers\ReportController;
use App\Controllers\RoleController;
use App\Controllers\SearchController;
use App\Controllers\SettingsController;
use App\Controllers\StatusTemplateController;
use App\Controllers\PlanningController;
use App\Controllers\TaskCollaborationController;
use App\Controllers\TaskController;
use App\Controllers\UserController;
use App\Middleware\AuthMiddleware;
use App\Middleware\RoleMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Route table.
 *
 * Slim runs middleware LIFO, so on a route the LAST ->add() runs FIRST. To put
 * a role check behind authentication, add the role middleware first and
 * AuthMiddleware last:
 *
 *     $group->get('/reports', [ReportController::class, 'index'])
 *         ->add(RoleMiddleware::allow('admin', 'manager'))
 *         ->add(AuthMiddleware::class);
 */
return static function (App $app): void {
    $app->get('/', [IndexController::class, 'index']);
    $app->get('/health', [HealthController::class, 'health']);

    // Not a static closure: Slim binds group callables to the container.
    $app->group('/api/v1', function (RouteCollectorProxy $group): void {
        $group->get('/ping', [HealthController::class, 'ping']);

        // The signed-in user's personal dashboard — their own workload, no
        // id-scoped routes, so (like /notifications) it needs no policy class.
        $group->get('/dashboard', [DashboardController::class, 'summary'])->add(AuthMiddleware::class);

        // Global Search across projects, tasks, users, comments and labels.
        $group->get('/search', [SearchController::class, 'index'])->add(AuthMiddleware::class);

        $group->group('/auth', function (RouteCollectorProxy $auth): void {
            // ---- Public ----------------------------------------------------
            $auth->post('/login', [AuthController::class, 'login']);
            $auth->post('/refresh', [AuthController::class, 'refresh']);
            $auth->post('/forgot-password', [PasswordController::class, 'forgot']);
            $auth->post('/reset-password', [PasswordController::class, 'reset']);

            // ---- Requires a valid access token ------------------------------
            $auth->get('/me', [AuthController::class, 'me'])
                ->add(AuthMiddleware::class);

            $auth->post('/logout', [AuthController::class, 'logout'])
                ->add(AuthMiddleware::class);

            $auth->post('/change-password', [PasswordController::class, 'change'])
                ->add(AuthMiddleware::class);

            $auth->patch('/timezone', [AuthController::class, 'updateTimezone'])
                ->add(AuthMiddleware::class);
        });

        // ---- User administration -------------------------------------------
        // No role gate here: UserPolicy decides, via the users.view/users.manage/
        // users.delete permissions (Settings > Permissions) plus Admin's fixed
        // full access - the same shape as /projects, /boards and /tasks below.
        // A route-level RoleMiddleware gate would silently block a role that
        // was just granted one of those permissions before UserPolicy ever runs.
        $group->group('/users', function (RouteCollectorProxy $users): void {
            $users->get('', [UserController::class, 'index']);
            $users->post('', [UserController::class, 'store']);
            $users->get('/{id:[0-9]+}', [UserController::class, 'show']);
            $users->put('/{id:[0-9]+}', [UserController::class, 'update']);
            $users->delete('/{id:[0-9]+}', [UserController::class, 'destroy']);
            $users->patch('/{id:[0-9]+}/activate', [UserController::class, 'activate']);
            $users->patch('/{id:[0-9]+}/deactivate', [UserController::class, 'deactivate']);
            $users->patch('/{id:[0-9]+}/restore', [UserController::class, 'restore']);
            $users->post('/{id:[0-9]+}/reset-password', [UserController::class, 'resetPassword']);
        })->add(AuthMiddleware::class);

        // ---- Projects -------------------------------------------------------
        // Open to every authenticated user: ProjectPolicy decides per project
        // what each caller may see and change, so no role gate belongs here.
        $group->group('/projects', function (RouteCollectorProxy $projects): void {
            $projects->get('', [ProjectController::class, 'index']);
            $projects->post('', [ProjectController::class, 'store']);
            $projects->get('/{id:[0-9]+}', [ProjectController::class, 'show']);
            $projects->put('/{id:[0-9]+}', [ProjectController::class, 'update']);
            $projects->delete('/{id:[0-9]+}', [ProjectController::class, 'destroy']);
            $projects->patch('/{id:[0-9]+}/archive', [ProjectController::class, 'archive']);
            $projects->patch('/{id:[0-9]+}/unarchive', [ProjectController::class, 'unarchive']);

            $projects->get('/{id:[0-9]+}/members', [ProjectController::class, 'members']);
            $projects->post('/{id:[0-9]+}/members', [ProjectController::class, 'addMember']);
            $projects->put('/{id:[0-9]+}/members/{userId:[0-9]+}', [ProjectController::class, 'updateMember']);
            $projects->delete('/{id:[0-9]+}/members/{userId:[0-9]+}', [ProjectController::class, 'removeMember']);

            // Listing and creating boards only ever make sense inside a
            // project, so they nest here; every other board action addresses
            // the board directly via the /boards group below.
            $projects->get('/{id:[0-9]+}/boards', [BoardController::class, 'index']);
            $projects->post('/{id:[0-9]+}/boards', [BoardController::class, 'store']);

            // The project-wide "all issues" view: search, filter, sort and
            // paginate across every board. The Kanban board itself uses
            // /boards/{id}/tasks instead (unpaginated, for drag-and-drop).
            $projects->get('/{id:[0-9]+}/tasks', [TaskController::class, 'forProject']);
            // One change to many of the project's issues - see TaskBulkService.
            $projects->post('/{id:[0-9]+}/tasks/bulk', [TaskCollaborationController::class, 'bulk']);
            $projects->get('/{id:[0-9]+}/epics', [PlanningController::class, 'epics']);

            // Labels are tags scoped to a project - the picker a task's
            // label_ids come from.
            $projects->get('/{id:[0-9]+}/labels', [LabelController::class, 'index']);
            $projects->post('/{id:[0-9]+}/labels', [LabelController::class, 'store']);
        })->add(AuthMiddleware::class);

        // ---- Boards ---------------------------------------------------------
        // Open to every authenticated user: BoardPolicy decides per board -
        // by delegating to the board's own project - what each caller may see
        // and change, so no role gate belongs here either.
        $group->group('/boards', function (RouteCollectorProxy $boards): void {
            $boards->get('/{id:[0-9]+}', [BoardController::class, 'show']);
            $boards->put('/{id:[0-9]+}', [BoardController::class, 'update']);
            $boards->delete('/{id:[0-9]+}', [BoardController::class, 'destroy']);
            $boards->patch('/{id:[0-9]+}/set-default', [BoardController::class, 'setDefault']);

            // The board's own columns - see BoardColumnService.
            $boards->post('/{id:[0-9]+}/statuses', [BoardColumnController::class, 'store']);
            $boards->put('/{id:[0-9]+}/statuses/order', [BoardColumnController::class, 'reorder']);
            $boards->map(['PUT', 'PATCH'], '/{id:[0-9]+}/statuses/{statusId:[0-9]+}', [BoardColumnController::class, 'update']);
            $boards->delete('/{id:[0-9]+}/statuses/{statusId:[0-9]+}', [BoardColumnController::class, 'destroy']);
            $boards->put('/{id:[0-9]+}/transitions', [BoardColumnController::class, 'transitions']);

            $boards->get('/{id:[0-9]+}/members', [BoardController::class, 'members']);
            $boards->post('/{id:[0-9]+}/members', [BoardController::class, 'addMember']);
            $boards->delete('/{id:[0-9]+}/members/{userId:[0-9]+}', [BoardController::class, 'removeMember']);

            // Listing and creating tasks (cards) only ever make sense inside a
            // board, so they nest here too; every other task action addresses
            // the task directly via the /tasks group below.
            $boards->get('/{id:[0-9]+}/tasks', [TaskController::class, 'index']);

            // Scrum planning: the backlog, sprints and velocity.
            $boards->get('/{id:[0-9]+}/backlog', [PlanningController::class, 'backlog']);
            $boards->get('/{id:[0-9]+}/sprints', [PlanningController::class, 'index']);
            $boards->post('/{id:[0-9]+}/sprints', [PlanningController::class, 'store']);
            $boards->get('/{id:[0-9]+}/velocity', [PlanningController::class, 'velocity']);
            $boards->post('/{id:[0-9]+}/tasks', [TaskController::class, 'store']);
        })->add(AuthMiddleware::class);

        // ---- Tasks (Kanban cards) --------------------------------------------
        // Open to every authenticated user: TaskPolicy decides per task - by
        // delegating to the task's own project - what each caller may do.
        $group->group('/tasks', function (RouteCollectorProxy $tasks): void {
            // One person's tasks across projects, and who can be picked.
            $tasks->get('', [TaskController::class, 'assigned']);
            $tasks->get('/assignees', [TaskController::class, 'assignees']);
            $tasks->get('/{id:[0-9]+}', [TaskController::class, 'show']);
            $tasks->get('/key/{key:[A-Za-z][A-Za-z0-9]*-[0-9]+}', [TaskController::class, 'showByKey']);

            // Links to other issues, and watchers.
            $tasks->get('/{id:[0-9]+}/links', [TaskCollaborationController::class, 'links']);
            $tasks->post('/{id:[0-9]+}/links', [TaskCollaborationController::class, 'addLink']);
            $tasks->get('/{id:[0-9]+}/watchers', [TaskCollaborationController::class, 'watchers']);
            $tasks->post('/{id:[0-9]+}/watch', [TaskCollaborationController::class, 'watch']);
            $tasks->delete('/{id:[0-9]+}/watch', [TaskCollaborationController::class, 'unwatch']);
            // PUT and PATCH behave the same: a partial update (fields left out
            // keep their value). PATCH is the accurate verb; PUT stays for
            // existing clients.
            $tasks->map(['PUT', 'PATCH'], '/{id:[0-9]+}', [TaskController::class, 'update']);
            $tasks->patch('/{id:[0-9]+}/move', [TaskController::class, 'move']);
            $tasks->delete('/{id:[0-9]+}', [TaskController::class, 'destroy']);

            // Uploading nests under the task (creation always nests under its
            // parent in this API); downloading and deleting address the
            // attachment directly via the /attachments group below.
            $tasks->post('/{id:[0-9]+}/attachments', [TaskController::class, 'uploadAttachment']);

            // Same nesting rule for comments and the discussion's activity feed.
            $tasks->get('/{id:[0-9]+}/comments', [CommentController::class, 'index']);
            $tasks->post('/{id:[0-9]+}/comments', [CommentController::class, 'store']);
            $tasks->get('/{id:[0-9]+}/activity', [CommentController::class, 'activity']);
        })->add(AuthMiddleware::class);

        // ---- Attachments ------------------------------------------------------
        $group->delete('/task-links/{id:[0-9]+}', [TaskCollaborationController::class, 'removeLink'])->add(AuthMiddleware::class);

        $group->group('/sprints', function (RouteCollectorProxy $sprints): void {
            $sprints->patch('/{id:[0-9]+}', [PlanningController::class, 'update']);
            $sprints->delete('/{id:[0-9]+}', [PlanningController::class, 'destroy']);
            $sprints->post('/{id:[0-9]+}/start', [PlanningController::class, 'start']);
            $sprints->post('/{id:[0-9]+}/complete', [PlanningController::class, 'complete']);
            $sprints->get('/{id:[0-9]+}/report', [PlanningController::class, 'report']);
        })->add(AuthMiddleware::class);

        $group->group('/attachments', function (RouteCollectorProxy $attachments): void {
            $attachments->get('/{id:[0-9]+}/download', [AttachmentController::class, 'download']);
            $attachments->delete('/{id:[0-9]+}', [AttachmentController::class, 'destroy']);
        })->add(AuthMiddleware::class);

        // ---- Comments ---------------------------------------------------------
        // Open to every authenticated user: CommentPolicy decides per comment -
        // by delegating to the task's project, plus authorship for edit/delete.
        $group->group('/comments', function (RouteCollectorProxy $comments): void {
            $comments->put('/{id:[0-9]+}', [CommentController::class, 'update']);
            $comments->delete('/{id:[0-9]+}', [CommentController::class, 'destroy']);
        })->add(AuthMiddleware::class);

        // ---- Notifications ------------------------------------------------------
        // A user's own inbox only - no id-scoped GET, no policy class (see
        // NotificationService); every query is inherently scoped to the caller.
        $group->group('/notifications', function (RouteCollectorProxy $notifications): void {
            $notifications->get('', [NotificationController::class, 'index']);
            $notifications->get('/unread-count', [NotificationController::class, 'unreadCount']);
            $notifications->patch('/read-all', [NotificationController::class, 'markAllRead']);
            $notifications->patch('/{id:[0-9]+}/read', [NotificationController::class, 'markRead']);
        })->add(AuthMiddleware::class);

        // ---- Reports ------------------------------------------------------------
        // Open to every authenticated user: Project Progress and the task-list
        // reports reuse ProjectPolicy's own visibility rule, so no extra gate
        // belongs at the route level. Employee Workload is the one exception -
        // ReportService checks admin/manager itself, same as GET /users.
        $group->group('/reports', function (RouteCollectorProxy $reports): void {
            $reports->get('/project-progress', [ReportController::class, 'projectProgress']);
            $reports->get('/employee-workload', [ReportController::class, 'employeeWorkload']);
            $reports->get(
                '/{type:completed-tasks|pending-tasks|overdue-tasks}',
                [ReportController::class, 'taskReport'],
            );
            $reports->get(
                '/{type:project-progress|employee-workload|completed-tasks|pending-tasks|overdue-tasks}/export',
                [ReportController::class, 'export'],
            );
        })->add(AuthMiddleware::class);

        // ---- Roles ---------------------------------------------------------
        // GET stays open to every signed-in user (it backs the role picker on
        // the user form). Mutations require the settings.manage_reference_data
        // permission (Admin always has it) - checked in RoleService, not here:
        // a route-level admin-only gate would block a role that was just
        // granted that permission from Settings > Permissions.
        $group->group('/roles', function (RouteCollectorProxy $roles): void {
            $roles->get('', [RoleController::class, 'index']);
            $roles->post('', [RoleController::class, 'store']);
            $roles->put('/{id:[0-9]+}', [RoleController::class, 'update']);
            $roles->delete('/{id:[0-9]+}', [RoleController::class, 'destroy']);
        })->add(AuthMiddleware::class);

        // ---- Priorities ------------------------------------------------------
        // Same shape as /roles: GET open (the task priority picker needs it),
        // mutations gated on settings.manage_reference_data in PriorityService.
        $group->group('/priorities', function (RouteCollectorProxy $priorities): void {
            $priorities->get('', [PriorityController::class, 'index']);
            $priorities->post('', [PriorityController::class, 'store']);
            $priorities->put('/{id:[0-9]+}', [PriorityController::class, 'update']);
            $priorities->delete('/{id:[0-9]+}', [PriorityController::class, 'destroy']);
        })->add(AuthMiddleware::class);

        // ---- Status templates --------------------------------------------------
        // The column sets a new board's board_statuses are copied from (see
        // BoardStatusRepository::seedDefaultsFor). Same shape again: GET open,
        // mutations gated on settings.manage_reference_data in StatusTemplateService.
        $group->group('/status-templates', function (RouteCollectorProxy $templates): void {
            $templates->get('', [StatusTemplateController::class, 'index']);
            $templates->post('', [StatusTemplateController::class, 'store']);
            $templates->put('/{id:[0-9]+}', [StatusTemplateController::class, 'update']);
            $templates->delete('/{id:[0-9]+}', [StatusTemplateController::class, 'destroy']);
        })->add(AuthMiddleware::class);

        // ---- Settings (SMTP + application) -------------------------------------
        // Gated on the settings.manage_app permission in SettingsService (Admin
        // always has it) - not a route-level role gate, for the same reason as
        // /roles above. Not a per-user preference either way (Theme and Profile,
        // the other two Settings-page tabs, need no API of their own: Theme is
        // client-only local storage, Profile already has one).
        $group->group('/settings', function (RouteCollectorProxy $settings): void {
            $settings->get('/smtp', [SettingsController::class, 'showSmtp']);
            $settings->put('/smtp', [SettingsController::class, 'updateSmtp']);
            $settings->post('/smtp/test', [SettingsController::class, 'testSmtp']);
            $settings->get('/application', [SettingsController::class, 'showApplication']);
            $settings->put('/application', [SettingsController::class, 'updateApplication']);
        })->add(AuthMiddleware::class);

        // Capability reference + editable grants for the Settings > Permissions
        // tab. GET is admin-only (enforced in PermissionService, matching
        // /users and /reports/employee-workload); the PUT is nested under
        // /roles since a grant set belongs to exactly one role.
        $group->get('/permissions', [PermissionController::class, 'index'])->add(AuthMiddleware::class);
        $group->put('/roles/{id:[0-9]+}/permissions', [PermissionController::class, 'updateForRole'])
            ->add(RoleMiddleware::allow('admin'))
            ->add(AuthMiddleware::class);

        // Feature routes go here.
    });
};
