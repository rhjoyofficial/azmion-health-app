<?php

declare(strict_types=1);

namespace App\Modules\AI\Settings;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\AI\Support\MayAnswer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Two settings say which AI runs: `ai.vendor_mode` is the ceiling and the `ai.adapter.*` choose below it (plan-WP-20). A choice above
 * the ceiling would only show later, as an AI that never answers, so it is refused when it is saved.
 */
final class VendorModeIsTheCeiling implements CrossSettingCheck
{
    private const string MODE = 'ai.vendor_mode';

    public function keys(): array
    {
        return [self::MODE, ...(new AdapterIsActiveVendor)->keys()];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        if ($key !== self::MODE) {
            $mode = $settings->fresh(self::MODE);

            return self::isUnder($value, $mode) ? null : "names {$value}, which ai.vendor_mode ({$mode}) does not allow";
        }
        foreach ((new AdapterIsActiveVendor)->keys() as $adapter) {
            $chosen = $settings->fresh($adapter);
            if (! self::isUnder($chosen, $value)) {
                return "would be below {$adapter} ({$chosen})";
            }
        }

        return null;
    }

    private static function isUnder(string $vendorKey, string $mode): bool
    {
        $kind = DB::table('ai_vendors')->where('key', $vendorKey)->value('kind');

        // A vendor nobody knows is the refusal of AdapterIsActiveVendor.
        return $kind === null || in_array($kind, MayAnswer::UNDER[$mode] ?? [], true);
    }
}
