<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** PATCH /admin/staff/{user} (plan-WP-09 decision 35): the work name (2 to 80 characters after trim), the title, the profile version, a reason. */
final class UpdateStaffProfileRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'displayName' => ['required', 'string', 'min:2', 'max:80'],
            'title' => ['nullable', 'string', 'max:80'],
            'version' => ['nullable', 'string', 'max:80'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
