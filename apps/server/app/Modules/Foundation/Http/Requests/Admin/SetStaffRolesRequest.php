<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /admin/staff/{user}/roles (plan-WP-09 decision 37): the whole requested set of role codes, the set version the page showed, a reason. */
final class SetStaffRolesRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'roles' => ['present', 'array', 'max:30'],
            'roles.*' => ['string', 'max:16'],
            'rolesVersion' => ['nullable', 'string', 'max:80'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
