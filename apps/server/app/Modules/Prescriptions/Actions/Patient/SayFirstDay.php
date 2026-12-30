<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Patient;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Prescriptions\Models\PrescriptionStart;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\CourseReminders;
use App\Modules\Prescriptions\Support\PatientPapers;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "I have the medicine" (plan-WP-17 decision 37): the first day of the course, as the person or a manager of the family says it. The whole
 * course moves with it, a line that continues another as well. It can be said again; the last word counts.
 */
final readonly class SayFirstDay
{
    public function __construct(
        private PatientPapers $papers,
        private PersonGuard $guard,
        private StillSignedIn $signedIn,
        private RxLocks $locks,
        private PrescriptionWords $words,
        private CourseReminders $reminders,
        private SettingsService $settings,
        private Clock $clock,
    ) {}

    /** @param  string  $day  "2027-01-15" */
    public function handle(User $by, string $prescriptionId, string $day): PrescriptionStart
    {
        $personId = $this->own($by, $prescriptionId);

        return DB::transaction(function () use ($by, $prescriptionId, $personId, $day): PrescriptionStart {
            $this->guard->hold($personId);
            $this->signedIn->assert($by->id);
            // Asked again behind the lock: the right may have ended in between.
            $this->own($by, $prescriptionId);
            $prescription = $this->locks->prescription(strtolower($prescriptionId));
            $version = PrescriptionVersion::query()->findOrFail((string) $prescription->current_version_id);
            if ($prescription->status === 'cancelled' || $version->status !== 'signed') {
                throw new RxProblem('paper_not_valid');
            }
            $this->assertDay($day, DhakaTime::date($version->signed_at ?? throw new LogicException('a signed version without its time')));
            $now = $this->clock->now();
            $start = PrescriptionStart::query()->updateOrCreate(['version_id' => $version->id], ['starts_on' => $day, 'said_by' => $by->id, 'updated_at' => $now]);
            $this->reminders->moveFirstDay($version, $this->words->readPatient((string) $version->patient_words_enc), $day);

            return $start;
        }, 3);
    }

    /** Nobody takes a medicine before it was written, and a day far away is a typing error. */
    private function assertDay(string $day, string $signedOn): void
    {
        $latest = CarbonImmutable::parse($signedOn, 'UTC')->addDays($this->settings->int('reminders.medicine_max_days'))->toDateString();
        if ($day < $signedOn || $day > $latest) {
            throw new RxProblem('first_day_outside', 422, 'day');
        }
    }

    private function own(User $by, string $prescriptionId): string
    {
        [$prescription, $basis] = $this->papers->find($by, $prescriptionId);

        return PatientPapers::isOwnSide($basis) ? $prescription->person_id : throw new NotFoundHttpException;
    }
}
