<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Brand;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /admin/brand (plan-WP-09 decisions 25 to 27): the five brand values, the brand version the page showed and one
 * reason. The phone format and the logo file are the settings' own checks (PhoneFormat, BrandLogoFile), run inside
 * the save; here only what never reaches them: control characters, sizes, a uuid.
 */
final class SaveBrandRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return BrandPreviewRequest::brandRules() + [
            'supportPhone' => ['required', 'string', 'max:40', 'not_regex:/[\x00-\x1F\x7F]/'],
            'brandVersion' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:500', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return BrandPreviewRequest::brandMessages() + ['supportPhone.*' => Words::get('admin_brand.error.phone')];
    }

    /** @return array{name_en: string, name_bn: string, logo_file: ?string, colour_tokens: array<string, string>, support_phone: string} */
    public function values(): array
    {
        $logo = $this->validated('logoFileId');
        /** @var array<string, string> $tokens */
        $tokens = (array) $this->validated('colourTokens');

        return [
            'name_en' => (string) $this->validated('nameEn'),
            'name_bn' => (string) ($this->validated('nameBn') ?? ''),
            'logo_file' => is_string($logo) ? $logo : null,
            'colour_tokens' => $tokens,
            'support_phone' => (string) $this->validated('supportPhone'),
        ];
    }

    public function brandVersion(): int
    {
        return (int) $this->validated('brandVersion');
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
