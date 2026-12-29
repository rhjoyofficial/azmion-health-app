<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\DB;

/** Which consults a notice may still lead this login to: only the own ones of an approved doctor (plan-WP-15 decision 16). */
final class NoticedConsults
{
    /**
     * @param  list<string>  $consultIds
     * @return list<string>
     */
    public function of(User $reader, array $consultIds): array
    {
        $doctorId = $consultIds === [] || $reader->account_kind !== 'doctor' ? null : ApprovedDoctor::idOf($reader);

        return $doctorId === null ? [] : array_values(DB::table('consults')->whereIn('id', $consultIds)->where('doctor_id', $doctorId)->pluck('id')->all());
    }
}
