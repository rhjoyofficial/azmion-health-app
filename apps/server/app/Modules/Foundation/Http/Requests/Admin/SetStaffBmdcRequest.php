<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /admin/staff/{user}/bmdc (plan-WP-09 decision 35): the number (empty clears it), the profile version, a reason. */
final class SetStaffBmdcRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'bmdcNumber' => ['nullable', 'string', 'max:40'],
            'version' => ['nullable', 'string', 'max:80'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
