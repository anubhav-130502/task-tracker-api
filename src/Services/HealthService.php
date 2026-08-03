<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;

/**
 * Reports whether the application and its dependencies are usable.
 */
final class HealthService extends AbstractService
{
    /**
     * @param array<string, mixed> $appSettings
     */
    public function __construct(
        private readonly Database $database,
        private readonly array $appSettings,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $databaseUp = $this->database->isConnected();

        return [
            'status'      => $databaseUp ? 'ok' : 'degraded',
            'application' => $this->appSettings['name'],
            'version'     => $this->appSettings['version'],
            'environment' => $this->appSettings['env'],
            'php'         => PHP_VERSION,
            'timestamp'   => gmdate(DATE_ATOM),
            'checks'      => [
                'database' => [
                    'status' => $databaseUp ? 'up' : 'down',
                    'driver' => $this->appSettings['db_driver'] ?? null,
                ],
            ],
        ];
    }

    public function isHealthy(): bool
    {
        return $this->database->isConnected();
    }
}
