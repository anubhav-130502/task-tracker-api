<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/roles/{id}/permissions
 *
 * Deliberately not `required`: an absent or empty array both mean "this role
 * has none of these permissions", not a validation failure - the field is
 * defaulted in PermissionController rather than forced present here. Each
 * key's existence in the permission catalog is checked in PermissionService,
 * not here - same division as label_ids on a task (shape here, meaning
 * there).
 */
final class UpdateRolePermissionsRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'permission_keys' => 'array|max:50',
        ];
    }
}
