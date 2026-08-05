<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\ForbiddenException;
use App\Middleware\AuthMiddleware;
use App\Models\Role;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A read-only capability matrix for the Settings > Permissions tab.
 *
 * This app has no separate, dynamically-configurable permissions table -
 * every check is a hard-coded rule inside a Policy class (ProjectPolicy,
 * TaskPolicy, UserPolicy, ...), several of them per-resource (a project
 * owner can do things a same-level teammate can't). Rather than build a
 * second, DB-backed permission system that would either duplicate those
 * rules or - worse - drift out of sync with what the Policy classes
 * actually enforce, this endpoint documents the REAL rules as data. It is
 * intentionally not an editable grid of checkboxes: a toggle here would
 * change nothing about how requests are actually authorised, and shipping
 * a settings control that silently does nothing is worse than not having one.
 */
final class PermissionController extends AbstractController
{
    /** GET /api/v1/permissions */
    public function index(Request $request, Response $response): Response
    {
        $actor = AuthMiddleware::user($request);

        if (!$actor->hasRole(Role::ADMIN)) {
            throw new ForbiddenException('Only an administrator can view the permissions matrix.');
        }

        return $this->ok($response, ['groups' => self::matrix()], 'Permissions retrieved.');
    }

    /**
     * @return list<array{group: string, capabilities: list<array{
     *     label: string, description: string, admin: bool, manager: bool, employee: bool,
     * }>}>
     */
    private static function matrix(): array
    {
        return [
            [
                'group' => 'Users',
                'capabilities' => [
                    ['label' => 'View the user directory', 'description' => 'Browse and search every account.', 'admin' => true, 'manager' => true, 'employee' => false],
                    ['label' => 'Create, suspend or delete users', 'description' => 'Manager cannot act on Admin accounts.', 'admin' => true, 'manager' => true, 'employee' => false],
                    ['label' => 'Change a user’s role', 'description' => 'Only Admin may promote someone to Admin.', 'admin' => true, 'manager' => false, 'employee' => false],
                ],
            ],
            [
                'group' => 'Projects',
                'capabilities' => [
                    ['label' => 'View a project', 'description' => 'Requires ownership, membership, or Admin.', 'admin' => true, 'manager' => true, 'employee' => true],
                    ['label' => 'Create a project', 'description' => '', 'admin' => true, 'manager' => true, 'employee' => false],
                    ['label' => 'Edit project details', 'description' => 'Or the project’s owner / project-level Manager.', 'admin' => true, 'manager' => true, 'employee' => false],
                    ['label' => 'Delete a project', 'description' => 'Or the project’s owner.', 'admin' => true, 'manager' => false, 'employee' => false],
                    ['label' => 'Manage project members', 'description' => 'Or the project’s owner / project-level Manager.', 'admin' => true, 'manager' => true, 'employee' => false],
                ],
            ],
            [
                'group' => 'Boards & Tasks',
                'capabilities' => [
                    ['label' => 'Create boards, tasks and comments', 'description' => 'Anyone with access to the project.', 'admin' => true, 'manager' => true, 'employee' => true],
                    ['label' => 'Edit any task in the project', 'description' => '', 'admin' => true, 'manager' => true, 'employee' => true],
                    ['label' => 'Delete a task', 'description' => 'Or the project’s owner / project-level Manager.', 'admin' => true, 'manager' => true, 'employee' => false],
                    ['label' => 'Edit or delete someone else’s comment', 'description' => 'Everyone may edit/delete their own.', 'admin' => true, 'manager' => false, 'employee' => false],
                ],
            ],
            [
                'group' => 'Reports',
                'capabilities' => [
                    ['label' => 'Project Progress / Completed / Pending / Overdue', 'description' => 'Scoped to projects the viewer can see.', 'admin' => true, 'manager' => true, 'employee' => true],
                    ['label' => 'Employee Workload', 'description' => 'Shows every teammate’s workload by name.', 'admin' => true, 'manager' => true, 'employee' => false],
                ],
            ],
            [
                'group' => 'Settings',
                'capabilities' => [
                    ['label' => 'Manage roles, priorities & board statuses', 'description' => '', 'admin' => true, 'manager' => false, 'employee' => false],
                    ['label' => 'Manage SMTP & application settings', 'description' => '', 'admin' => true, 'manager' => false, 'employee' => false],
                    ['label' => 'Change own theme & profile', 'description' => 'A personal preference, not an admin setting.', 'admin' => true, 'manager' => true, 'employee' => true],
                ],
            ],
        ];
    }
}
