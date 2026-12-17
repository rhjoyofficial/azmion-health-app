<?php

declare(strict_types=1);

namespace App\Modules\AI\Settings;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * spec/08 2.12 `ai.adapter.*` "key of an active `ai_vendors` row" (07 section 3, FR-AID-08). The definition's allowed
 * list holds the three seeded vendor keys (plan-WP-05 decision 18); this check adds "and that vendor is active now".
 * Registered by the AI module provider. Switching off a vendor that an adapter still names is the vendor Action's
 * refusal (WP-20), not this check's.
 */
final class AdapterIsActiveVendor implements CrossSettingCheck
{
    public const array CAPABILITIES = ['stt_batch', 'stt_live', 'llm', 'ocr'];

    public function keys(): array
    {
        return array_map(fn (string $capability): string => "ai.adapter.{$capability}", self::CAPABILITIES);
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $active = DB::table('ai_vendors')->where('key', $value)->where('is_active', true)->exists();

        return $active ? null : "names the AI vendor {$value}, which is not an active vendor";
    }
}
