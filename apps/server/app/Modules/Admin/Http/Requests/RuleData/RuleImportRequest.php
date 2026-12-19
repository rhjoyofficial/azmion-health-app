<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\RuleData;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST .../import, multipart { file, confirmReplace } (decision 20): a CSV text file of at most 1 MB. The lines are
 * checked by RuleSetService; whether the draft holds entries (and so needs confirmReplace) is the controller's.
 */
final class RuleImportRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:1024', 'mimes:csv,txt'],
            'confirmReplace' => ['sometimes', 'boolean'],
        ];
    }

    public function contents(): string
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? (string) $file->get() : '';
    }

    public function confirmsReplace(): bool
    {
        return $this->boolean('confirmReplace');
    }
}
