<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Areas;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /admin/areas/{area} (plan-WP-09 decision 23): { nameBn, nameEn (1 to 100, no control character), sort (0 to
 * 9999), version (the row ETag), reason (1 to 500) }. Anything else in the body (code, level, parent) is ignored: those
 * never change.
 */
final class UpdateAreaRequest extends FormRequest
{
    use ProblemValidation;

    private const string NO_CONTROL = '/[\x00-\x1F\x7F]/u';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'nameBn' => ['required', 'string', 'max:100', 'not_regex:'.self::NO_CONTROL],
            'nameEn' => ['required', 'string', 'max:100', 'not_regex:'.self::NO_CONTROL],
            'sort' => ['required', 'integer', 'between:0,9999'],
            'version' => ['required', 'string', 'max:64'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /** @return array{name_bn: string, name_en: string, sort: int} */
    public function values(): array
    {
        return [
            'name_bn' => trim((string) $this->validated('nameBn')),
            'name_en' => trim((string) $this->validated('nameEn')),
            'sort' => (int) $this->validated('sort'),
        ];
    }

    public function version(): string
    {
        return (string) $this->validated('version');
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
