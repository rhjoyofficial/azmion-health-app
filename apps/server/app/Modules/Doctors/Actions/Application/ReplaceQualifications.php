<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Doctors\Support\PapersToCheckAgain;
use Illuminate\Support\Facades\DB;

/**
 * The degrees of an application, the whole list at once in the order of the form (plan-WP-11 decision 12: at most 12). A new
 * or changed one lets the accepted documents about degrees wait for a reviewer again (PapersToCheckAgain).
 */
final class ReplaceQualifications
{
    public const int MAX = 12;

    public function __construct(
        private readonly OwnDoctor $own,
        private readonly AuditLogger $audit,
        private readonly PapersToCheckAgain $papers,
    ) {}

    /**
     * @param  list<array{degree: string, institute: string|null, year: int|null}>  $rows
     *
     * @throws DoctorProblem
     */
    public function handle(User $user, array $rows): void
    {
        DB::transaction(function () use ($user, $rows): void {
            $doctor = $this->own->lockApplication($user);
            $before = $doctor->qualifications()->orderBy('sort')->get()
                ->map(fn (DoctorQualification $q): array => ['degree' => $q->degree, 'institute' => $q->institute, 'year' => $q->year])->all();

            $doctor->qualifications()->delete();
            foreach ($rows as $index => $row) {
                $doctor->qualifications()->create([...$row, 'sort' => $index + 1]);
            }
            ETag::touch('doctors', $doctor->id);
            $this->audit->audit('doctor.profile_updated', $doctor,
                ['qualification_count' => count($before), 'qualifications' => $before],
                ['qualification_count' => count($rows), 'qualifications' => $rows]);
            $this->papers->reset($doctor, PapersToCheckAgain::degreeChanges($before, $rows));
        }, 3);
    }
}
