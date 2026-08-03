<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\BoardController;
use App\Controllers\HealthController;
use App\Controllers\IndexController;
use App\Controllers\PasswordController;
use App\Controllers\ProjectController;
use App\Controllers\RoleController;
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
        });

        // ---- User administration -------------------------------------------
        // LIFO: AuthMiddleware is added last so it runs FIRST and supplies the
        // user that RoleMiddleware then checks. Employees never reach these.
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
        })
            ->add(RoleMiddleware::allow('admin', 'manager'))
            ->add(AuthMiddleware::class);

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

            $boards->get('/{id:[0-9]+}/members', [BoardController::class, 'members']);
            $boards->post('/{id:[0-9]+}/members', [BoardController::class, 'addMember']);
            $boards->delete('/{id:[0-9]+}/members/{userId:[0-9]+}', [BoardController::class, 'removeMember']);
        })->add(AuthMiddleware::class);

        // Any signed-in user may read the role list (needed to render a badge).
        $group->get('/roles', [RoleController::class, 'index'])->add(AuthMiddleware::class);

        // Feature routes go here.
    });
};
