<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use Illuminate\Support\Facades\DB;

/**
 * The approved doctors whose free times hang on one speciality (plan-WP-11 decision 37, R12 point 5): it is on the profile,
 * on a block of the weekly plan or on extra hours. Whoever switches a speciality or gives it its first price queues a
 * reconcile for them.
 */
final class SpecialityDoctors
{
    /** @return list<string> */
    public static function ids(string $specialityId): array
    {
        /** @var list<string> $ids */
        $ids = array_column(DB::select(<<<'SQL'
            SELECT d.id FROM doctors d
             WHERE d.status = 'approved' AND d.id IN (
                   SELECT doctor_id FROM doctor_specialities WHERE speciality_id = :link
                   UNION SELECT doctor_id FROM schedule_templates WHERE speciality_id = :block
                   UNION SELECT doctor_id FROM schedule_exceptions WHERE speciality_id = :extra)
             ORDER BY d.id
            SQL, ['link' => $specialityId, 'block' => $specialityId, 'extra' => $specialityId]), 'id');

        return $ids;
    }

    /** Its name in an address, while it is switched on. */
    public static function slug(string $specialityId): ?string
    {
        /** @var string|null */
        return DB::table('specialities')->where('id', $specialityId)->where('is_active', true)->value('slug');
    }

    /** Is this speciality switched on? */
    public static function isOffered(string $specialityId): bool
    {
        return DB::table('specialities')->where('id', $specialityId)->where('is_active', true)->exists();
    }

    /** Working doctors who have it as the primary one: above none it can not be switched off (decision 25). */
    public static function primaryCount(string $specialityId): int
    {
        return DB::table('doctor_specialities as l')->join('doctors as d', 'd.id', '=', 'l.doctor_id')
            ->where('l.speciality_id', $specialityId)->where('l.is_primary', true)->whereIn('d.status', ['approved', 'suspended'])->count();
    }
}
