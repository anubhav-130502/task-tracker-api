<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Builds the pagination envelope shared by every list endpoint.
 */
final class Paginator
{
    public const DEFAULT_PER_PAGE = 15;
    public const MAX_PER_PAGE     = 100;

    /**
     * Clamp a client-supplied page size into a sane range so a single request
     * can never ask for the whole table.
     */
    public static function perPage(mixed $requested): int
    {
        $perPage = is_numeric($requested) ? (int) $requested : self::DEFAULT_PER_PAGE;

        return max(1, min(self::MAX_PER_PAGE, $perPage));
    }

    public static function page(mixed $requested): int
    {
        $page = is_numeric($requested) ? (int) $requested : 1;

        return max(1, $page);
    }

    /**
     * @param list<mixed> $items
     *
     * @return array{items: list<mixed>, pagination: array<string, int|null>}
     */
    public static function result(array $items, int $total, int $page, int $perPage): array
    {
        $lastPage = $total === 0 ? 1 : (int) ceil($total / $perPage);
        $count    = count($items);

        return [
            'items'      => $items,
            'pagination' => [
                'total'        => $total,
                'per_page'     => $perPage,
                'current_page' => $page,
                'last_page'    => $lastPage,
                'from'         => $count === 0 ? null : (($page - 1) * $perPage) + 1,
                'to'           => $count === 0 ? null : (($page - 1) * $perPage) + $count,
            ],
        ];
    }
}
