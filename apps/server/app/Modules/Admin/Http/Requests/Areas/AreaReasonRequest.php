<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Areas;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** DELETE /admin/areas/{area} (plan-WP-09 decision 23): { reason (1 to 500) }. */
final class AreaReasonRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
