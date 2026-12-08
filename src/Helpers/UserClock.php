<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * "Today" as the signed-in user experiences it.
 *
 * The database session runs in UTC (see Database::options), so MySQL's
 * CURDATE() is the UTC date - for a user in India it is still "yesterday"
 * until 05:30 local time, which made the dashboard and reports disagree with
 * the board (whose overdue badge uses the browser's local date) every night.
 * Queries that depend on the date bind these values instead.
 *
 * users.timezone is kept in sync with the browser by the frontend
 * (AuthService::syncTimezone), so it matches what the board shows.
 */
final class UserClock
{
    /** The user's current local date, as Y-m-d. */
    public static function today(User $user, ?DateTimeImmutable $now = null): string
    {
        return self::now($user, $now)->format('Y-m-d');
    }

    /**
     * The user's current UTC offset as "+05:30" / "-04:00" - for CONVERT_TZ(),
     * which accepts numeric offsets even where MySQL's named time zone tables
     * are not loaded (as on a default XAMPP install).
     */
    public static function utcOffset(User $user, ?DateTimeImmutable $now = null): string
    {
        return self::now($user, $now)->format('P');
    }

    private static function now(User $user, ?DateTimeImmutable $now): DateTimeImmutable
    {
        return ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(self::zone($user));
    }

    private static function zone(User $user): DateTimeZone
    {
        try {
            return new DateTimeZone($user->timezone !== '' ? $user->timezone : 'UTC');
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }
}
