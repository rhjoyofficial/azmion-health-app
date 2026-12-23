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
}
