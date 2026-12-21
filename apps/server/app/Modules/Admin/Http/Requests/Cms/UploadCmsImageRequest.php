<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /admin/cms/images (plan-WP-09 decision 44): multipart { file }, at most the admin setting
 * `uploads.max_original_mb`. What the bytes are (PNG or JPEG) is read by ImageReencoder in UploadCmsImage, never from
 * the name or the declared type.
 */
final class UploadCmsImageRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $settings = app(SettingsService::class);

        return ['file' => ['required', 'file', 'max:'.($settings->int('uploads.max_original_mb') * 1024)]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $words = Words::get('admin_cms.image.refused');

        return ['file.file' => $words, 'file.max' => $words, 'file.uploaded' => $words];
    }

    public function bytes(): string
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? (string) file_get_contents($file->getRealPath()) : '';
    }
}
