<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Brand;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\BrandTokens;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admin/brand/preview (plan-WP-09 decision 25): { nameEn, nameBn, colourTokens, logoFileId }. Saves nothing.
 * Token names are the seven fixed ones only and every value is #RRGGBB, so nothing else can reach a <style>. The
 * same field rules serve the save (SaveBrandRequest).
 */
final class BrandPreviewRequest extends FormRequest
{
    use ProblemValidation;

    public const string HEX = '/\A#[0-9A-Fa-f]{6}\z/';

    /** @return array<string, mixed> */
    public static function brandRules(): array
    {
        return [
            'nameEn' => ['required', 'string', 'min:2', 'max:40'],
            // An empty Bangla name is a real choice (Bangla screens then show the English name).
            'nameBn' => ['present', 'nullable', 'string', 'min:2', 'max:40'],
            'colourTokens' => ['required', 'array', 'array:'.implode(',', array_keys(BrandTokens::DESIGN))],
            'colourTokens.*' => ['required', 'string', 'regex:'.self::HEX],
            'logoFileId' => ['present', 'nullable', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public static function brandMessages(): array
    {
        return [
            'nameEn.*' => Words::get('admin_brand.name_error'),
            'nameBn.*' => Words::get('admin_brand.name_error'),
            'colourTokens.*.*' => Words::get('admin_brand.colour_error'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::brandRules();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::brandMessages();
    }

    /** @return array<string, string> */
    public function colourTokens(): array
    {
        /** @var array<string, string> $tokens */
        $tokens = (array) $this->validated('colourTokens');

        return $tokens;
    }
}
