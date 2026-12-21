<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /admin/roles/{role}/permissions (plan-WP-09 decision 33): the keys to add and to remove, the role's version, a reason. */
final class SaveRolePermissionsRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'add' => ['present', 'array', 'max:200'],
            'add.*' => ['string', 'max:100'],
            'remove' => ['present', 'array', 'max:200'],
            'remove.*' => ['string', 'max:100'],
            'version' => ['required', 'string', 'max:80'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
