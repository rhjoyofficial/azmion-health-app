<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\DB;

/** Which reports after a consult a notice may still lead this login to (plan-WP-17 decision 39): the own side, and the doctor it was sent to. */
final readonly class NoticedReports
{
    public function __construct(private PersonGuard $guard) {}

    /**
     * @param  list<string>  $ids  of `doctor_chats`
     * @return list<string>
     */
    public function of(User $reader, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('doctor_chats')->whereIn('id', $ids)->where('origin', 'report_followup')->get(['id', 'person_id', 'assigned_doctor_id'])->all();
        if ($reader->account_kind === 'doctor') {
            $doctorId = $rows === [] ? null : ApprovedDoctor::idOf($reader);

            return $doctorId === null ? [] : array_values(array_column(array_filter($rows, static fn (object $row): bool => $row->assigned_doctor_id === $doctorId), 'id'));
        }
        $allowed = [];
        foreach (array_unique(array_column($rows, 'person_id')) as $personId) {
            $basis = $this->guard->basisOf($reader, $personId, Scope::Prescriptions);
            $allowed[$personId] = $basis !== null && PatientPapers::isOwnSide($basis);
        }

        return array_values(array_column(array_filter($rows, static fn (object $row): bool => $allowed[$row->person_id]), 'id'));
    }
}
