<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Settings;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** GET /admin/settings/scope-targets/{type}?q= (decision 6): a search term of 2 to 50 characters. */
final class ScopeTargetRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['q' => ['required', 'string', 'min:2', 'max:50']];
    }

    public function term(): string
    {
        return trim((string) $this->validated('q'));
    }
}
