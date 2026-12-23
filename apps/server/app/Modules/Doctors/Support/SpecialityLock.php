<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use Illuminate\Support\Facades\DB;

/**
 * Is the doctor's primary speciality in use, held so until the end of the transaction (review of W11-B, L1)? The catalogue
 * switches a speciality off with a write on its row and then looks for doctors who work with it: without this shared lock the
 * two would not see each other, and somebody would work in a speciality that is off. Reviewers do not wait for each other.
 *
 * The catalogue takes the speciality and then the doctors, this the other way round: when both meet, the database ends one of
 * them and its transaction runs again.
 */
final class SpecialityLock
{
    public static function primaryIsInUse(string $doctorId): bool
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT s.is_active FROM doctor_specialities l JOIN specialities s ON s.id = l.speciality_id
             WHERE l.doctor_id = ?::uuid AND l.is_primary
               FOR SHARE OF s
            SQL, [$doctorId]);

        return $row !== null && (bool) $row->is_active;
    }
}
