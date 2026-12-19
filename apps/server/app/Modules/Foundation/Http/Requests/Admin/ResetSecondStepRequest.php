<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/staff/{user}/reset-second-step (plan-WP-07 decision 16): a reason, and the approving admin when the target holds ADM. */
final class ResetSecondStepRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'approverId' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
