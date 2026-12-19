<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Areas;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /admin/areas/import (plan-WP-09 decision 23): multipart { file (a CSV, at most 1 MB), apply (false: preview,
 * true: add) }. The content rules (UTF-8, header, 5,000 rows, each line) are the Action's.
 */
final class ImportAreasRequest extends FormRequest
{
    use ProblemValidation;

    public const int MAX_KB = 1024;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.self::MAX_KB],
            'apply' => ['required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['file.max' => Words::get('admin_areas.import.error.size')];
    }

    public function csv(): string
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? (string) file_get_contents($file->getRealPath()) : '';
    }

    public function applies(): bool
    {
        return $this->boolean('apply');
    }
}
