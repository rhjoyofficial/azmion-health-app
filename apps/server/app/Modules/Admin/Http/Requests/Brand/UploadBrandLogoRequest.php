<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Brand;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /admin/brand/logo (plan-WP-09 decision 25): multipart { file }, at most 1 MB. What the bytes are (PNG only,
 * 128 to 2048 px) is read by ImageReencoder in UploadBrandLogo, never from the name or the declared type.
 */
final class UploadBrandLogoRequest extends FormRequest
{
    use ProblemValidation;

    public const int MAX_KB = 1024;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['file' => ['required', 'file', 'max:'.self::MAX_KB]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['file.max' => Words::get('admin_brand.logo.refused'), 'file.file' => Words::get('admin_brand.logo.refused')];
    }

    public function bytes(): string
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? (string) file_get_contents($file->getRealPath()) : '';
    }
}
