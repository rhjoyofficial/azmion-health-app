<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\RuleData;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admin/rule-data/{word}: a new draft { title, changeNote, copyActive } (plan-WP-09 decision 12). The route's
 * `can:` key and the service decide who may; this only checks the shape.
 */
final class RuleDraftRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'changeNote' => ['required', 'string', 'max:2000'],
            'copyActive' => ['sometimes', 'boolean'],
        ];
    }

    public function title(): string
    {
        return trim((string) $this->validated('title'));
    }

    public function changeNote(): string
    {
        return trim((string) $this->validated('changeNote'));
    }

    public function copyActive(): bool
    {
        return $this->boolean('copyActive');
    }
}
