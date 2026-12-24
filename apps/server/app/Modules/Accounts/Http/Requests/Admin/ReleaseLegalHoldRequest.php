<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** DELETE /admin/legal-holds/{hold} (plan-WP-08 decision 34): why the hold ends, 1 to 500 characters. */
final class ReleaseLegalHoldRequest extends FormRequest
{
    use ProblemValidation;

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');
        if (is_string($reason)) {
            $this->merge(['reason' => trim($reason)]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }
}
