<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What a guest may read of the prices of a doctor (plan-WP-11 decision 48): for each active speciality of the doctor, each
 * kind and mode, the price in force at one instant, which is the doctor's own one, else the one of the speciality. A price
 * that waits for its day is never here.
 */
final class PublicFees
{
    /** Active specialities of `doctor_specialities l`, with the prices in force; needs two bound moments. */
    private const string IN_FORCE = <<<'SQL'
          FROM doctor_specialities l
          JOIN specialities s ON s.id = l.speciality_id AND s.is_active
          JOIN fee_schedules f ON f.speciality_id = l.speciality_id AND (f.doctor_id = l.doctor_id OR f.doctor_id IS NULL)
               AND f.valid_from <= ?::timestamptz AND (f.valid_to IS NULL OR f.valid_to > ?::timestamptz)
        SQL;

    /**
     * The lowest price of a scheduled consult of the doctor `d.id`, as a lateral join named `fee` with the column `taka`.
     *
     * @return array{0: string, 1: list<string>} the SQL and its values
     */
    public static function lowestScheduled(CarbonImmutable $at): array
    {
        return ['LEFT JOIN LATERAL (SELECT min(price.fee_taka) AS taka FROM (
                SELECT DISTINCT ON (l.speciality_id, f.mode) f.fee_taka '.self::IN_FORCE." WHERE l.doctor_id = d.id AND f.booking_kind = 'scheduled'
                ORDER BY l.speciality_id, f.mode, f.doctor_id NULLS LAST) price) fee ON true", [FeeRows::text($at), FeeRows::text($at)]];
    }

    /**
     * @param  list<string>  $doctorIds
     * @return list<stdClass> doctor_id, speciality_id, booking_kind, mode, fee_taka; the primary speciality first
     */
    public function of(array $doctorIds, CarbonImmutable $at): array
    {
        $rows = DB::select('SELECT * FROM (SELECT DISTINCT ON (l.doctor_id, l.speciality_id, f.booking_kind, f.mode)
                l.doctor_id, l.speciality_id, l.is_primary, s.sort, s.name_en, f.booking_kind, f.mode, f.fee_taka '.self::IN_FORCE.'
             WHERE l.doctor_id = ANY(?::uuid[])
             ORDER BY l.doctor_id, l.speciality_id, f.booking_kind, f.mode, f.doctor_id NULLS LAST) price
             ORDER BY doctor_id, is_primary DESC, sort, name_en, speciality_id, array_position(ARRAY['."'".implode("','", FeeKey::KINDS)."'".'], booking_kind), mode DESC',
            [FeeRows::text($at), FeeRows::text($at), '{'.implode(',', $doctorIds).'}']);

        return array_values($rows);
    }
}
