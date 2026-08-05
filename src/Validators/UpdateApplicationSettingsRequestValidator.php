<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/settings/application
 */
final class UpdateApplicationSettingsRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'          => 'nullable|string|min:2|max:80',
            'support_email' => 'nullable|email|max:255',
            'timezone'      => 'nullable|string|max:64',
        ];
    }

    protected function messages(): array
    {
        return [
            'support_email.email' => 'Support email must be a valid email address.',
        ];
    }
}
