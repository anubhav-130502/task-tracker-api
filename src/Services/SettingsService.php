<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PermissionRepository;
use App\Repositories\SettingsRepository;
use Throwable;

/**
 * DB-backed settings that used to be .env-only: SMTP and general
 * application config. Gated on the settings.manage_app permission throughout
 * (Admin always has it) - these affect every user (what emails look like,
 * how the app identifies itself), not one caller's own preferences the way
 * Theme is.
 *
 * .env still supplies the STARTING values (see the *_DEFAULTS constants,
 * sourced from config/settings.php at construction) so a fresh install
 * with no `settings` rows yet behaves exactly as it did before this table
 * existed; saving here simply adds an override on top.
 */
final class SettingsService extends AbstractService
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly MailService $mail,
        private readonly PermissionRepository $permissions,
        private readonly array $smtpDefaults,
        private readonly array $appDefaults,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getSmtp(User $actor): array
    {
        $this->assertIsAdmin($actor);

        $merged = $this->settings->forGroup('smtp') + $this->smtpDefaults;

        return [
            'driver'       => (string) $merged['driver'],
            'host'         => (string) $merged['host'],
            'port'         => (int) $merged['port'],
            'username'     => (string) $merged['username'],
            // The real password is never sent back to the client - only
            // whether one is currently set, so the form can show a
            // placeholder instead of a blank/leaked secret.
            'has_password' => trim((string) $merged['password']) !== '',
            'encryption'   => (string) $merged['encryption'],
            'from_address' => (string) $merged['from_address'],
            'from_name'    => (string) $merged['from_name'],
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function updateSmtp(User $actor, array $data): array
    {
        $this->assertIsAdmin($actor);

        $current = $this->settings->forGroup('smtp') + $this->smtpDefaults;

        $values = [
            'driver'       => (string) ($data['driver'] ?? $current['driver']),
            'host'         => trim((string) ($data['host'] ?? $current['host'])),
            'port'         => (string) ($data['port'] ?? $current['port']),
            'username'     => trim((string) ($data['username'] ?? $current['username'])),
            'encryption'   => (string) ($data['encryption'] ?? $current['encryption']),
            'from_address' => trim((string) ($data['from_address'] ?? $current['from_address'])),
            'from_name'    => trim((string) ($data['from_name'] ?? $current['from_name'])),
        ];

        // Only overwrite the stored password if the client actually sent a
        // non-empty one - GET never echoes the real value back, so a form
        // re-submitted without touching this field must not blank it out.
        $values['password'] = array_key_exists('password', $data) && trim((string) $data['password']) !== ''
            ? (string) $data['password']
            : (string) $current['password'];

        $this->settings->putGroup('smtp', $values, $actor->id);

        return $this->getSmtp($actor);
    }

    /**
     * Sends a real email through whatever SMTP settings are saved right
     * now, bypassing MailService's normal "log instead of send" and
     * "swallow failures" behaviour - the entire point of a connectivity
     * test is to surface the real error to the admin, not hide it.
     *
     * @throws Throwable if delivery fails, message safe to show verbatim
     */
    public function sendTestEmail(User $actor): void
    {
        $this->assertIsAdmin($actor);

        $name = trim($actor->firstName . ' ' . $actor->lastName) ?: $actor->email;
        $this->mail->sendTest($actor->email, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function getApplication(User $actor): array
    {
        $this->assertIsAdmin($actor);

        return $this->settings->forGroup('app') + $this->appDefaults;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function updateApplication(User $actor, array $data): array
    {
        $this->assertIsAdmin($actor);

        $current = $this->settings->forGroup('app') + $this->appDefaults;

        $values = [
            'name'          => trim((string) ($data['name'] ?? $current['name'])) ?: (string) $this->appDefaults['name'],
            'support_email' => trim((string) ($data['support_email'] ?? $current['support_email'])),
            'timezone'      => trim((string) ($data['timezone'] ?? $current['timezone'])) ?: 'UTC',
        ];

        $this->settings->putGroup('app', $values, $actor->id);

        return $this->getApplication($actor);
    }

    private function assertIsAdmin(User $actor): void
    {
        if (!$actor->hasRole(Role::ADMIN) && !$this->permissions->roleHasPermission($actor->roleId, 'settings.manage_app')) {
            throw new ForbiddenException('Only an administrator can manage settings.');
        }
    }
}
