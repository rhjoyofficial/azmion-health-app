<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/roles (plan-WP-09 decision 32): the role to copy, the new code and both names, a reason. */
final class DuplicateRoleRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'sourceRoleId' => ['required', 'uuid'],
            'code' => ['required', 'string', 'max:16'],
            'nameBn' => ['required', 'string', 'max:80'],
            'nameEn' => ['required', 'string', 'max:80'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
