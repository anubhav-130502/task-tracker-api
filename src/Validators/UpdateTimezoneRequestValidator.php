<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PATCH /api/v1/auth/timezone
 *
 * The one field a user may change about their own account with no
 * admin/manage permission at all - the frontend calls this silently right
 * after login with the browser's detected IANA zone (e.g. "Asia/Kolkata"),
 * so "Timezone" on the Profile page reflects where someone actually is
 * instead of sitting on the "UTC" default forever.
 */
final class UpdateTimezoneRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'timezone' => 'required|string|max:64',
        ];
    }
}
