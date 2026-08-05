<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\NotificationService;
use App\Validators\ListNotificationsRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The signed-in user's own notification inbox. There is no id-scoped GET -
 * a notification is only ever read in the context of "my list" - and no
 * DELETE; the product surface is read + mark read, matching what the
 * Angular panel actually needs.
 */
final class NotificationController extends AbstractController
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly ListNotificationsRequestValidator $listValidator,
    ) {
    }

    /** GET /api/v1/notifications */
    public function index(Request $request, Response $response): Response
    {
        $query  = $this->listValidator->validate($this->query($request));
        $result = $this->notifications->list(AuthMiddleware::user($request), $query);

        return $this->ok($response, $result, 'Notifications retrieved.');
    }

    /** GET /api/v1/notifications/unread-count */
    public function unreadCount(Request $request, Response $response): Response
    {
        $count = $this->notifications->unreadCount(AuthMiddleware::user($request));

        return $this->ok($response, ['unread_count' => $count], 'Unread count retrieved.');
    }

    /** PATCH /api/v1/notifications/{id}/read */
    public function markRead(Request $request, Response $response, array $args): Response
    {
        $this->notifications->markRead(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, [], 'Notification marked as read.');
    }

    /** PATCH /api/v1/notifications/read-all */
    public function markAllRead(Request $request, Response $response): Response
    {
        $updated = $this->notifications->markAllRead(AuthMiddleware::user($request));

        return $this->ok($response, ['updated' => $updated], 'All notifications marked as read.');
    }
}
