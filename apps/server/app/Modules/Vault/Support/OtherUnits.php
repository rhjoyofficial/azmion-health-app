<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/** The unit many reports print for a value that is typed in another one: the box says that it is not for that one. */
final class OtherUnits
{
    /** @var array<string, string|null>|null */
    private static ?array $units = null;

    public static function of(string $code): ?string
    {
        self::$units ??= array_column(require database_path('data/observation-types.php'), 'other_unit', 'code');

        return self::$units[$code] ?? null;
    }
}
