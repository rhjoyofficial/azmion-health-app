<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * plan-WP-09 decision 25: `brand.logo_file` is null (the bundled mark) or the id of a live `files` row in public-media
 * whose object key is exactly `brand/{its own id}` and whose type is image/png (what UploadBrandLogo stores after the
 * re-encode). Any other file, a CMS picture included, is refused on every write path, not only on AD-38. Registered by
 * the Admin module (AdminServiceProvider), which owns the logo upload.
 */
final class BrandLogoFile implements CrossSettingCheck
{
    public const string KEY = 'brand.logo_file';

    public function keys(): array
    {
        return [self::KEY];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! Str::isUuid($value)) {
            return 'must be null or the id of an uploaded logo';
        }

        return self::isLive($value) ? null : 'must be the id of a live PNG logo uploaded on the brand page';
    }

    /** A live PNG under brand/{its own id} in public-media: the one rule for "an uploaded logo" (also BrandTheme). */
    public static function isLive(string $fileId): bool
    {
        if (! Str::isUuid($fileId)) {
            return false;
        }
        $id = strtolower($fileId);

        return DB::table('files')
            ->where('id', $id)
            ->where('bucket', 'public-media')
            ->where('object_key', 'brand/'.$id)
            ->where('mime', 'image/png')
            ->whereNull('deleted_at')
            ->exists();
    }
}
