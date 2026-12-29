<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;

/** How many pages will come, and how large the file was on the device (plan-WP-18 decisions 9 and 10). */
final class OpenUploadRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page_count' => ['bail', 'required', 'integer', 'between:1,'.$this->maxPages()],
            'from_pdf' => ['bail', 'required', 'boolean'],
            'original_bytes' => ['bail', 'required', 'integer', 'between:1,'.$this->maxMb() * 1024 * 1024],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'page_count.between' => Words::get('vault.form.page_count', ['max' => $this->maxPages()]),
            'original_bytes.between' => Words::get('vault.form.original_bytes', ['mb' => $this->maxMb()]),
        ];
    }

    public function pageCount(): int
    {
        return $this->integer('page_count');
    }

    public function fromPdf(): bool
    {
        return $this->boolean('from_pdf');
    }

    public function originalBytes(): int
    {
        return $this->integer('original_bytes');
    }

    private function maxPages(): int
    {
        return app(SettingsService::class)->int('vault.item_max_pages');
    }

    private function maxMb(): int
    {
        return app(SettingsService::class)->int('uploads.max_original_mb');
    }
}
