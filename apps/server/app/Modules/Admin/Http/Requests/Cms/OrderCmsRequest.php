<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /admin/cms/entries/{entry}/order (plan-WP-09 decision 42a): { sort: 0 to 9999, version: the row version the
 * page showed }. No reason. A missing or old version is answered stale_write by SetCmsEntryOrder.
 */
final class OrderCmsRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'sort' => ['required', 'integer', 'min:0', 'max:9999'],
            'version' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $words = Words::get('admin_cms.order.error');

        return ['sort.required' => $words, 'sort.integer' => $words, 'sort.min' => $words, 'sort.max' => $words];
    }

    public function sort(): int
    {
        return (int) $this->validated('sort');
    }

    public function version(): ?string
    {
        $version = $this->validated('version');

        return is_string($version) && $version !== '' ? $version : null;
    }
}
