<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Modules\Prescriptions\Models\FollowUpPlan;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionChangeWatch;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Vault\Actions\Items\CreateSystemVaultItem;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What the patient's side gets with a signature and with a cancel, in the same transaction (plan-WP-17 decisions 22, 26, 36 to 38): the paper
 * among the health records, the time line, the reminders, the next visit, the watch over a change, and the notices.
 */
final readonly class PatientRows
{
    public function __construct(
        private PrescriptionWords $words,
        private CreateSystemVaultItem $records,
        private CourseReminders $reminders,
        private PrescriptionNotices $notices,
        private Clock $clock,
    ) {}

    /** @param  string  $doctorUserId  who signed */
    public function signed(Prescription $prescription, PrescriptionVersion $version, ?string $oldVersionId, string $doctorUserId): void
    {
        if ($oldVersionId !== null) {
            $this->reminders->stop($oldVersionId);
            FollowUpPlan::query()->where('version_id', $oldVersionId)->where('status', 'planned')->update(['status' => 'skipped', 'updated_at' => $this->clock->now()]);
        }
        $this->fill($prescription, $version, $doctorUserId);
        if ($oldVersionId !== null) {
            $this->watch($version->id, 'changed');
        }
        $this->notices->signed($prescription, $version, isChange: $oldVersionId !== null);
        $this->notices->privateNotes($prescription, $version);
    }

    public function cancelled(Prescription $prescription, PrescriptionVersion $version): void
    {
        $this->reminders->stop($version->id);
        FollowUpPlan::query()->where('version_id', $version->id)->where('status', 'planned')->update(['status' => 'skipped', 'updated_at' => $this->clock->now()]);
        $this->watch($version->id, 'cancelled');
        $this->notices->cancelled($prescription, $version);
    }

    /** The rows alone, for a prescription that was signed before this part stood (practice data of 17a): FillPatientRowsJob. */
    public function fill(Prescription $prescription, PrescriptionVersion $version, string $doctorUserId): void
    {
        $words = $this->words->readPatient((string) $version->patient_words_enc);
        $signedAt = $version->signed_at ?? throw new LogicException('a draft has no rows for the patient');
        $this->records->handle($prescription->person_id, $prescription->id, $version->id, $this->title($prescription->person_id, $words->date), $words->date, $signedAt, $doctorUserId);
        if ($version->status !== 'signed') {
            return;
        }
        $this->reminders->make($prescription->person_id, $version, $words);
        if ($words->followUpOn !== null) {
            FollowUpPlan::query()->create(['version_id' => $version->id, 'due_on' => $words->followUpOn, 'mode' => $version->mode_at_sign, 'status' => 'planned',
                'created_at' => $this->clock->now(), 'updated_at' => $this->clock->now()]);
        }
    }

    private function watch(string $versionId, string $what): void
    {
        $now = $this->clock->now();
        PrescriptionChangeWatch::query()->create(['version_id' => $versionId, 'what' => $what, 'told_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** Stored once, so in the language of the person. */
    private function title(string $personId, string $day): string
    {
        $locale = DB::table('persons')->where('id', $personId)->value('preferred_language') === 'en' ? 'en' : 'bn';

        return RxText::in($locale, 'rx_my.record_title', ['date' => DateFormat::date(DhakaTime::dayStart($day))]);
    }
}
