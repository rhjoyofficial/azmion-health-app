<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\DB;

/** Which prescriptions a notice may still lead this login to: what the reader may open now (plan-WP-15 decision 16). */
final readonly class NoticedPrescriptions
{
    public function __construct(private PersonGuard $guard, private PrivacyFilter $privacy) {}

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function of(User $reader, array $ids): array
    {
        $rows = $ids === [] ? [] : DB::table('prescriptions')->whereIn('id', $ids)->get(['id', 'person_id', 'doctor_id'])->all();
        if ($reader->account_kind === 'doctor') {
            $doctorId = $rows === [] ? null : ApprovedDoctor::idOf($reader);

            return $doctorId === null ? [] : array_values(array_column(array_filter($rows, static fn (object $row): bool => $row->doctor_id === $doctorId), 'id'));
        }
        $allowed = [];
        foreach (array_unique(array_column($rows, 'person_id')) as $personId) {
            $allowed[$personId] = $this->guard->basisOf($reader, $personId, Scope::Prescriptions) !== null;
        }
        $rows = array_values(array_filter($rows, static fn (object $row): bool => $allowed[$row->person_id]));
        $hides = $this->privacy->hidesMany(array_map(static fn (object $row): array => [$reader, $row->person_id, $row->id], $rows), HiddenItemType::Prescription->value);

        return array_values(array_column(array_filter($rows, static fn (object $row, int $index): bool => ! $hides[$index], ARRAY_FILTER_USE_BOTH), 'id'));
    }
}
