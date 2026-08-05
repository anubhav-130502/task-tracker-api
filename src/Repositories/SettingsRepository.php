<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Reads and writes the generic `settings` key-value table (see
 * 020_create_settings_table.sql). Keys are namespaced by dot - "smtp.host",
 * "app.name" - so `forGroup()` can fetch or replace a whole group (everything
 * one Settings-page tab edits) in one call, with the prefix stripped so
 * callers work with plain keys ("host", not "smtp.host").
 */
final class SettingsRepository extends AbstractRepository
{
    /**
     * @return array<string, string|null>
     */
    public function forGroup(string $prefix): array
    {
        $rows = $this->fetchAll(
            "SELECT `key`, `value` FROM settings WHERE `key` LIKE :prefix",
            ['prefix' => $prefix . '.%'],
        );

        $result = [];

        foreach ($rows as $row) {
            $key            = substr((string) $row['key'], strlen($prefix) + 1);
            $result[$key]   = $row['value'];
        }

        return $result;
    }

    public function get(string $key): ?string
    {
        $value = $this->fetchColumn('SELECT `value` FROM settings WHERE `key` = :key LIMIT 1', ['key' => $key]);

        return $value === false ? null : $value;
    }

    /**
     * Upserts every key in $values under "$prefix.$key" in one transaction -
     * a settings form always saves its whole group at once, never one field.
     *
     * @param array<string, string|null> $values
     */
    public function putGroup(string $prefix, array $values, ?int $updatedBy): void
    {
        $this->transaction(function () use ($prefix, $values, $updatedBy): void {
            foreach ($values as $key => $value) {
                $this->execute(
                    'INSERT INTO settings (`key`, `value`, updated_by)
                     VALUES (:key, :value, :updated_by)
                     ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_by = VALUES(updated_by)',
                    ['key' => $prefix . '.' . $key, 'value' => $value, 'updated_by' => $updatedBy],
                );
            }
        });
    }
}
