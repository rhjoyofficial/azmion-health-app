<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Patient;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Support\CourseReminders;
use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\PatientPapers;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The bell of one medicine: on or off, and at which times (plan-WP-17 decision 37). By the person or a manager of the family. The days are
 * the doctor's and not changed here, and neither is how many times a day: a bell less would be a dose less.
 */
final readonly class ChangeReminder
{
    public function __construct(
        private PatientPapers $papers,
        private PersonGuard $guard,
        private StillSignedIn $signedIn,
        private RxLocks $locks,
        private CourseReminders $reminders,
        private Clock $clock,
    ) {}

    /** @param  list<string>  $times  "08:00", as many as the medicine has */
    public function handle(User $by, string $reminderId, bool $isOn, array $times): MedicationReminder
    {
        [$personId, $prescriptionId] = $this->own($by, $reminderId);

        return DB::transaction(function () use ($by, $reminderId, $personId, $prescriptionId, $isOn, $times): MedicationReminder {
            $this->guard->hold($personId);
            $this->signedIn->assert($by->id);
            $this->own($by, $reminderId);
            $this->locks->prescription($prescriptionId);
            $reminder = MedicationReminder::query()->findOrFail(strtolower($reminderId));
            $versionId = $reminder->prescriptionItem()->join('prescription_versions as v', 'v.id', '=', 'prescription_items.version_id')->where('v.status', 'signed')->value('v.id');
            if (! is_string($versionId)) {
                throw new RxProblem('paper_not_valid');
            }
            sort($times);
            // Counted by the signed line and never by the row, which can be changed: a bell more would be a dose more.
            $line = DoseLine::of(PrescriptionItem::query()->findOrFail($reminder->prescription_item_id));
            if (count(array_unique($times)) !== count($times) || count($times) !== $this->reminders->timesADay($line)) {
                throw new RxProblem('times_count', 422, 'times');
            }
            $reminder->update(['is_active' => $isOn, 'paused_by' => $isOn ? null : $by->id, 'times_local' => $times, 'updated_at' => $this->clock->now()]);
            $this->reminders->forgetPlanned($versionId);

            return $reminder;
        }, 3);
    }

    /** @return array{0: string, 1: string} person and prescription */
    private function own(User $by, string $reminderId): array
    {
        $prescriptionId = Str::isUuid($reminderId) ? DB::table('medication_reminders as r')->join('prescription_items as i', 'i.id', '=', 'r.prescription_item_id')
            ->join('prescription_versions as v', 'v.id', '=', 'i.version_id')->where('r.id', strtolower($reminderId))->value('v.prescription_id') : null;
        if (! is_string($prescriptionId)) {
            throw new NotFoundHttpException;
        }
        [$prescription, $basis] = $this->papers->find($by, $prescriptionId);

        return PatientPapers::isOwnSide($basis) ? [$prescription->person_id, $prescription->id] : throw new NotFoundHttpException;
    }
}
