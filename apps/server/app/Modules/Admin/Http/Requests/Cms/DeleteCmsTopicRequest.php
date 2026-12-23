<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * DELETE /admin/cms/topics/{topic} (plan-WP-10 decision 22a): { version: the row version the page showed }. A missing or
 * old version is answered stale_write by DeleteCmsTopic.
 */
final class DeleteCmsTopicRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['version' => ['nullable', 'string', 'max:200']];
    }

    public function version(): ?string
    {
        $version = $this->validated('version');

        return is_string($version) ? $version : null;
    }
}
