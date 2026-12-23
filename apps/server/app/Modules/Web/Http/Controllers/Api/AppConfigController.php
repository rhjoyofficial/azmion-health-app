<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers\Api;

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\BrandTheme;
use App\Core\Ui\BrandTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * GET /api/v1/meta/app-config (plan-WP-09 decisions 28 and 52; spec/05 M01): what every app reads before sign-in.
 * Public by design (no account exists yet), throttle `public`, no session. Only the setting keys of PUBLIC_KEYS are
 * ever read, each `is_sensitive = false`, and only their GLOBAL values (a role override never shows). A strong ETag
 * (SHA-256 of the exact body) with Cache-Control no-cache: the app always asks, and a 304 costs no body.
 */
final class AppConfigController
{
    /** The allow-list of decision 28: no other setting key is read here. */
    public const array PUBLIC_KEYS = [
        'brand.name_en', 'brand.name_bn', 'brand.logo_file', 'brand.colour_tokens', 'brand.support_phone',
        'lang.enabled', 'lang.patient_default', 'lang.staff_default', 'lang.digits', 'lang.number_grouping',
        'app.min_version', 'app_lock.background_seconds', 'ai.indicator', 'reviews.ratings_enabled', 'videos.enabled',
    ];

    public function __construct(private readonly SettingsService $settings) {}

    public function __invoke(Request $request): Response|JsonResponse
    {
        $response = new JsonResponse($this->body());
        $etag = '"'.hash('sha256', (string) $response->getContent()).'"';

        $headers = ['ETag' => $etag, 'Cache-Control' => 'no-cache, private'];
        $asked = array_map(trim(...), explode(',', (string) $request->headers->get('If-None-Match', '')));
        if (in_array($etag, $asked, true)) {
            return new Response('', 304, $headers);
        }

        return $response->withHeaders($headers);
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        $nameEn = (string) $this->value('brand.name_en');
        $nameBn = $this->value('brand.name_bn');
        $latest = [];
        foreach (DB::table('app_versions')->orderBy('created_at')->orderBy('id')->get(['app', 'platform', 'latest_version', 'min_supported_version', 'store_url']) as $row) {
            $latest[(string) $row->app][(string) $row->platform] = [
                'latest_version' => (string) $row->latest_version,
                'min_supported_version' => (string) $row->min_supported_version,
                'store_url' => $row->store_url === null ? null : (string) $row->store_url,
            ];
        }

        return [
            'brand' => [
                'name_en' => $nameEn,
                'name_bn' => is_string($nameBn) && $nameBn !== '' ? $nameBn : $nameEn,
                'logo_url' => BrandTheme::logoUrl($this->value('brand.logo_file')),
                'colour_tokens' => BrandTokens::fromSetting($this->value('brand.colour_tokens'))->safe()->values(),
                'support_phone' => (string) $this->value('brand.support_phone'),
                'brand_version' => $this->settings->brandVersion(),
            ],
            'lang' => [
                'enabled' => $this->value('lang.enabled'),
                'patient_default' => $this->value('lang.patient_default'),
                'staff_default' => $this->value('lang.staff_default'),
                'digits' => $this->value('lang.digits'),
                'number_grouping' => $this->value('lang.number_grouping'),
            ],
            // An object also while no version is stored: an empty PHP array would go out as a list.
            'app' => ['min_version' => $this->value('app.min_version'), 'latest' => (object) $latest],
            'app_lock' => ['background_seconds' => $this->value('app_lock.background_seconds')],
            'switches' => [
                'ai_indicator' => $this->value('ai.indicator'),
                'reviews_ratings_enabled' => $this->value('reviews.ratings_enabled'),
                'videos_enabled' => $this->value('videos.enabled'),
            ],
        ];
    }

    /** A global value of an allow-listed key; anything else is a programming error. */
    private function value(string $key): mixed
    {
        if (! in_array($key, self::PUBLIC_KEYS, true)) {
            throw new LogicException("{$key} is not on the app-config allow-list");
        }

        return $this->settings->get($key, SettingScope::global());
    }
}
