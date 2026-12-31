<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Why the deletion the brake stopped may go on (`retention_runs_release_check` has the same ends). */
final class ReleaseRunRequest extends FormRequest
{
    use ProblemValidation;

    public const int REASON_MIN = 10;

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
        return ['reason' => ['required', 'string', 'min:'.self::REASON_MIN, 'max:500']];
    }
}
