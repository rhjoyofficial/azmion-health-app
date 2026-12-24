<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Http\PublicUrl;
use App\Modules\Payments\Models\FeeSchedule;
use Carbon\CarbonImmutable;

/**
 * One price as the pages of the admin panel show it (`FeeRow` in doctors-pages.d.ts).
 *
 * @phpstan-type StaffWrite array{url: string, stepUp: true}
 * @phpstan-type FeeRow array{id: string, kind: string, mode: string, feeTaka: int, validFrom: string, isFuture: bool, withdraw: StaffWrite|null}
 */
final class FeeRowProps
{
    /**
     * @param  string|null  $owner  the address of the record it belongs to; null when this reader may not withdraw it
     * @return FeeRow
     */
    public static function of(FeeSchedule $fee, CarbonImmutable $now, ?string $owner): array
    {
        $isFuture = $fee->valid_from > $now;

        return [
            'id' => $fee->id,
            'kind' => $fee->booking_kind,
            'mode' => $fee->mode,
            'feeTaka' => $fee->fee_taka,
            'validFrom' => $fee->valid_from->utc()->toIso8601ZuluString(),
            'isFuture' => $isFuture,
            'withdraw' => $isFuture && $owner !== null ? self::write("{$owner}/fees/{$fee->id}") : null,
        ];
    }

    /** @return StaffWrite every write of a price asks for the PIN again */
    public static function write(string $path): array
    {
        return ['url' => PublicUrl::to($path), 'stepUp' => true];
    }
}
