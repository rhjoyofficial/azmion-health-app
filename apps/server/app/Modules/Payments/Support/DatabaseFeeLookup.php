<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Contracts\FeeQuote;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * FeeLookup over `fee_schedules` (plan-WP-11 decision 27). It reads by the instant it is given, so a price that waits for its
 * day changes no quote before that day; the platform's share is read at the same instant.
 */
final class DatabaseFeeLookup implements FeeLookup
{
    public function __construct(private readonly SettingsService $settings) {}

    public function for(string $doctorId, string $specialityId, string $bookingKind, string $mode, CarbonImmutable $at): ?FeeQuote
    {
        return $this->read($doctorId, $specialityId, $bookingKind, $mode, $at);
    }

    public function forSpeciality(string $specialityId, string $bookingKind, string $mode, CarbonImmutable $at): ?FeeQuote
    {
        return $this->read(null, $specialityId, $bookingKind, $mode, $at);
    }

    public function hasPrice(string $specialityId, string $bookingKind, array $modes, CarbonImmutable $at): bool
    {
        $moment = FeeRows::text($at);

        return DB::table('fee_schedules')->where('speciality_id', $specialityId)->where('booking_kind', $bookingKind)->whereIn('mode', $modes)->whereNull('doctor_id')
            ->where('valid_from', '<=', $moment)->where(static fn (Builder $end) => $end->whereNull('valid_to')->orWhere('valid_to', '>', $moment))->exists();
    }

    /** Without a doctor the statement compares with NULL and finds only the prices of the speciality. */
    private function read(?string $doctorId, string $specialityId, string $bookingKind, string $mode, CarbonImmutable $at): ?FeeQuote
    {
        $key = new FeeKey($specialityId, $bookingKind, $mode, $doctorId);
        $moment = FeeRows::text($at);
        $row = DB::selectOne(<<<'SQL'
            SELECT id, fee_taka, platform_fee_bp FROM fee_schedules
             WHERE speciality_id = ?::uuid AND booking_kind = ? AND mode = ? AND (doctor_id = ?::uuid OR doctor_id IS NULL)
               AND valid_from <= ?::timestamptz AND (valid_to IS NULL OR valid_to > ?::timestamptz)
             ORDER BY doctor_id NULLS LAST LIMIT 1
            SQL, [$key->specialityId, $key->bookingKind, $key->mode, $key->doctorId, $moment, $moment]);
        if ($row === null) {
            return null;
        }

        $share = $row->platform_fee_bp
            ?? $this->settings->fresh('payments.platform_fee_bp', SettingScope::lookup(doctor: $doctorId, speciality: $specialityId), $at);

        return new FeeQuote($row->id, $row->fee_taka, is_int($share) ? $share : throw new LogicException('payments.platform_fee_bp is not a whole number'));
    }
}
