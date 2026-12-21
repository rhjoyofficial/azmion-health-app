<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/staff/{user}/reset-second-step (plan-WP-07 decision 16): a reason. An admin's reset waits for a second admin (FIX-1). */
final class ResetSecondStepRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
