<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\Paginator;
use App\Models\Notification;
use App\Models\User;
use App\Repositories\NotificationRepository;

/**
 * Read side of a user's notification inbox. Writing a notification is not
 * here - it happens inline wherever the triggering event is already being
 * handled (TaskService, CommentService), right alongside the matching email
 * (see MailService) - so the two never drift out of sync with each other.
 *
 * Every method is implicitly scoped to the acting user; there is no
 * "view someone else's notifications" case, so no separate policy class
 * exists for this aggregate - the repository's own WHERE user_id = ? is the
 * whole authorization story (see NotificationRepository).
 */
final class NotificationService extends AbstractService
{
    public function __construct(private readonly NotificationRepository $notifications)
    {
    }

    /**
     * @param array<string, mixed> $query Already validated by ListNotificationsRequestValidator.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int|null>}
     */
    public function list(User $actor, array $query): array
    {
        $page       = Paginator::page($query['page'] ?? null);
        $perPage    = Paginator::perPage($query['per_page'] ?? null);
        $unreadOnly = filter_var($query['unread_only'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $result = $this->notifications->forUser($actor->id, $unreadOnly, $page, $perPage);

        return Paginator::result(
            array_map(static fn (Notification $n): array => $n->toArray(), $result['items']),
            $result['total'],
            $page,
            $perPage,
        );
    }

    public function unreadCount(User $actor): int
    {
        return $this->notifications->unreadCount($actor->id);
    }

    /**
     * Silently a no-op for a notification that does not exist or does not
     * belong to the caller - see NotificationRepository::markRead(). A
     * clearer error would tell a caller whether an id merely belongs to
     * someone else, which is not this endpoint's business to reveal.
     */
    public function markRead(User $actor, int $id): void
    {
        $this->notifications->markRead($id, $actor->id);
    }

    /**
     * @return int How many notifications were newly marked read.
     */
    public function markAllRead(User $actor): int
    {
        return $this->notifications->markAllRead($actor->id);
    }
}
