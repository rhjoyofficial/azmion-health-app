<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** DELETE /admin/cms/images/{file} (plan-WP-09 decision 44): { reason }. */
final class DeleteCmsImageRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/']];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
