<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Settings\SettingsService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The query of the public CMS reads (plan-WP-09 decision 45, spec/05 M15): ?locale=bn|en (without it, the admin
 * setting `lang.patient_default`), and for the post list ?cursor= and ?limit= (1 to 100, 20 when absent; spec/05 1.5).
 * Anyone may call (the route is public, the limiter `public`).
 */
final class PublicCmsRequest extends FormRequest
{
    use ProblemValidation;

    public const int DEFAULT_LIMIT = 20;

    public const int MAX_LIMIT = 100;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'locale' => ['sometimes', 'string', 'in:bn,en'],
            'cursor' => ['sometimes', 'string', 'max:200'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ];
    }

    public function locale(): string
    {
        $asked = $this->validated('locale');
        if (is_string($asked)) {
            return $asked;
        }
        $settings = app(SettingsService::class);
        $default = $settings->get('lang.patient_default');

        return $default === 'en' ? 'en' : 'bn';
    }

    public function cursor(): ?string
    {
        $cursor = $this->validated('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    public function limit(): int
    {
        $limit = $this->validated('limit');

        return $limit === null ? self::DEFAULT_LIMIT : (int) $limit;
    }
}
