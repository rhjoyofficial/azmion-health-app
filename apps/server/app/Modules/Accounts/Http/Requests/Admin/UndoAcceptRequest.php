<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The written reason for taking an accepted deletion back (AD-23, decision 33): 10 to 300 characters. */
final class UndoAcceptRequest extends FormRequest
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
        return ['reason' => ['required', 'string', 'min:10', 'max:300']];
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
