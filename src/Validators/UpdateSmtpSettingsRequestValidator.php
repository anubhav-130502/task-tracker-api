<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/settings/smtp
 */
final class UpdateSmtpSettingsRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'driver'       => 'nullable|string|in:log,smtp',
            'host'         => 'nullable|string|max:255',
            'port'         => 'nullable|integer|between:1,65535',
            'username'     => 'nullable|string|max:255',
            // Absent entirely = leave the stored password untouched (see
            // SettingsService::updateSmtp); this rule only validates it
            // when the client does send one.
            'password'     => 'nullable|string|max:255',
            'encryption'   => 'nullable|string|in:tls,ssl,',
            'from_address' => 'nullable|email|max:255',
            'from_name'    => 'nullable|string|max:100',
        ];
    }

    protected function messages(): array
    {
        return [
            'driver.in'       => 'Driver must be "log" (test mode) or "smtp" (real delivery).',
            'encryption.in'   => 'Encryption must be tls, ssl, or left blank for none.',
            'from_address.email' => 'From address must be a valid email.',
        ];
    }
}
