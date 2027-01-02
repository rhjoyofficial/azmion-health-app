<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Support;

use App\Core\Audit\AccessLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Prescriptions\Documents\RxDrawings;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\CourseReminders;
use App\Modules\Prescriptions\Support\DosePictures;
use App\Modules\Prescriptions\Support\PatientPapers;
use App\Modules\Prescriptions\Support\PictureCell;
use App\Modules\Prescriptions\Support\PrivateNote;
use App\Modules\Prescriptions\Support\PrivateNotes;
use App\Modules\Prescriptions\Support\ReportAccess;
use App\Modules\Prescriptions\Support\RxText;
use App\Modules\Prescriptions\Support\ShownPrescription;
use App\Modules\Prescriptions\Support\WaitingLines;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What the pages of the patient show of a prescription (RxPatientPaper in types/prescriptions-patient.d.ts). Only the patient's part of the
 * signed words; every address is made here, and one that this reader may not use is not there.
 */
final readonly class PatientPage
{
    public function __construct(private DosePictures $pictures, private SettingsService $settings, private AccessLogger $log, private FileStore $files,
        private PrivateNotes $notes, private CourseReminders $reminders, private ReportAccess $reports, private ConsultStates $consults, private PersonNames $names) {}

    /** The list of one person. */
    public static function listUrl(string $personId): string
    {
        return "/app/people/{$personId}/prescriptions";
    }

    /** One paper: its address names no person, so a link in a message tells nobody whose it is. */
    public static function url(string $prescriptionId, string $more = ''): string
    {
        return "/app/prescriptions/{$prescriptionId}{$more}";
    }

    /** Where a visit with this doctor is booked for this person. */
    public static function bookUrl(string $personId, ?string $doctorId): string
    {
        return "/app/people/{$personId}/book".($doctorId === null ? '' : "?doctor={$doctorId}");
    }

    /** The bar "acting for" names the person of the page. Null: the own records, or a reader who acts for nobody. */
    public static function barName(PersonBasis $basis, string $name): ?string
    {
        return in_array($basis, [PersonBasis::FamilyManager, PersonBasis::Caregiver], true) ? $name : null;
    }

    /** @throws ModelNotFoundException a 404: the person is gone */
    public function nameOf(string $personId): string
    {
        return $this->names->ofPerson($personId) ?? throw new ModelNotFoundException;
    }

    /** One line in the access log for a reading by somebody else than the person (plan-WP-17 decision 40). */
    public function logRead(PersonBasis $basis, string $personId, Model $subject): void
    {
        if ($basis !== PersonBasis::Own) {
            $this->log->log($personId, $subject, PersonAccess::accessBasis($basis));
        }
    }

    /** @return array<string, mixed> */
    public function of(ShownPrescription $shown, User $viewer, string $locale): array
    {
        $personId = $shown->prescription->person_id;
        $name = $this->nameOf($personId);
        [$id, $version, $basis] = [$shown->prescription->id, $shown->version, $shown->basis];
        $endedAt = $version->endedAt();
        $words = WordsJson::of($shown->words);
        // The row of pictures with its words, as on the paper.
        $words['lines'] = array_map(fn (WordsLine $line, array $json): array => [...$json, 'routeText' => RxText::in($locale, 'rx_paper.route.'.$line->route),
            'cells' => array_map(self::cell(...), $this->pictures->cells($line->dose, $locale))], $shown->words->lines, $words['lines']);

        return [
            'barName' => self::barName($basis, $name),
            // The person reads it in the own login: nobody has to ask them to open it there.
            'isOwn' => $basis === PersonBasis::Own,
            'listUrl' => self::listUrl($personId),
            'person' => ['name' => $name, 'hasLogin' => $this->names->loginsOf([$personId]) !== []],
            'words' => $words,
            'state' => match ($version->status) {
                'signed' => 'valid', 'cancelled' => 'cancelled', default => 'replaced'
            },
            'endedOn' => $endedAt === null ? null : DhakaTime::date($endedAt),
            'cancelReason' => $version->status === 'cancelled' ? $version->cancel_reason : null,
            // Written by the doctor for the patient to read, as the reason of a stop is; only the first version has none.
            'changeReason' => $version->amend_reason,
            'newestUrl' => $shown->isNewest() ? null : self::url($id),
            'today' => $shown->today,
            'firstDay' => $shown->firstDay,
            'pdf' => ['isReady' => $version->pdf_file_id !== null, 'url' => $this->fileLink($shown)],
            'versions' => array_map(static fn (PrescriptionVersion $one): array => [
                'version' => $one->version_no, 'date' => $one->signed_at === null ? '' : DhakaTime::date($one->signed_at), 'isShown' => $one->id === $version->id,
                'url' => self::url($id, "/versions/{$one->version_no}"),
            ], $shown->versions),
            'officePhone' => $this->settings->string('brand.support_phone'),
            'reportUrl' => $this->reportUrl($shown, $viewer),
            // Sending medicines to a pharmacy (plan-WP-22 decision 5), with the yes of the own side.
            'pharmacyUrl' => $shown->isNewest() && $version->status === 'signed' && $shown->words->lines !== [] && PatientPapers::isOwnSide($basis)
                && in_array('medicine', $this->settings->list('services.enabled_kinds'), true) ? self::url($id, '/pharmacy') : null,
            // The next visit is with the doctor who wrote this (decision 38).
            'bookUrl' => $shown->words->followUpOn !== null && $version->status === 'signed' && PatientPapers::isOwnSide($basis)
                ? self::bookUrl($personId, $shown->prescription->doctor_id) : null,
            ...$this->ownSide($shown, $viewer),
        ];
    }

    /**
     * What this reader may do with a paper that counts: say the first day, change a bell, answer a note about a private medicine. Whoever may
     * not gets an empty list or null, and nothing says that there is something.
     *
     * @return array<string, mixed>
     */
    private function ownSide(ShownPrescription $shown, User $viewer): array
    {
        [$id, $version] = [$shown->prescription->id, $shown->version];
        if ($version->status !== 'signed') {
            return ['startUrl' => null, 'firstDayFrom' => null, 'reminders' => [], 'notes' => []];
        }
        $isOwnSide = PatientPapers::isOwnSide($shown->basis);
        $places = array_flip(array_map(static fn (PrescriptionItem $item): string => $item->id, CourseReminders::items($version)));
        $notes = $this->notes->of($viewer, $shown->prescription->person_id, $version->id);
        // Only somebody who may see the note learns that a bell waits for it.
        $waiting = $notes->contains(static fn (PrivateNote $note): bool => $note->isSerious && ! $note->isRead) ? WaitingLines::of($version->id) : [];

        return [
            'startUrl' => $isOwnSide ? self::url($id, '/start') : null,
            'firstDayFrom' => $version->signed_at === null ? null : DhakaTime::date($version->signed_at),
            'reminders' => $isOwnSide ? array_values($this->reminders->ofVersion($version->id)->sortBy(static fn (MedicationReminder $one): int => $places[$one->prescription_item_id])
                ->map(static fn (MedicationReminder $one): array => [
                    'index' => $places[$one->prescription_item_id], 'isOn' => $one->is_active, 'waits' => in_array($one->prescription_item_id, $waiting, true),
                    'times' => array_map(static fn (string $time): string => substr($time, 0, 5), $one->times_local), 'minutesBefore' => $one->minutes_before,
                    'url' => "/app/medicine-reminders/{$one->id}",
                ])->all()) : [],
            'notes' => array_values($notes->map(static fn (PrivateNote $note): array => [
                'medicine' => $note->medicine, 'otherMedicine' => $note->hiddenMedicine, 'isSerious' => $note->isSerious, 'isRead' => $note->isRead, 'isShown' => $note->isShownToDoctor,
                'readUrl' => $note->isRead || $shown->basis === PersonBasis::Shared ? null : "/app/private-conflicts/{$note->id}/read",
                'showUrl' => $note->isShownToDoctor || ! $isOwnSide ? null : "/app/private-conflicts/{$note->id}/show",
            ])->all()),
        ];
    }

    /** Where a report for the doctor of this consult is sent (decision 39); null when this reader sends none or the free days are over. */
    private function reportUrl(ShownPrescription $shown, User $viewer): ?string
    {
        $consultId = $shown->prescription->consult_id;
        $mayAsk = PatientPapers::isOwnSide($shown->basis) && $this->reports->basis($viewer, $shown->prescription->person_id, $consultId) !== null;

        return $mayAsk && $this->reports->isOpen($this->consults->get($consultId)) ? "/app/consults/{$consultId}/report" : null;
    }

    /**
     * The same drawing as on the paper, as plain values.
     *
     * @return array<string, mixed> RxCell
     */
    private static function cell(PictureCell $cell): array
    {
        return ['picture' => $cell->picture, 'drawing' => $cell->drawing === null ? null : RxDrawings::shapes($cell->drawing), 'label' => $cell->label, 'value' => $cell->value, 'boxes' => $cell->boxes];
    }

    /** Signed and short-lived. Whoever only reads what was shared reads on the page, and saves nothing. */
    private function fileLink(ShownPrescription $shown): ?string
    {
        $file = $shown->basis === PersonBasis::Shared || $shown->version->pdf_file_id === null ? null
            : StoredFile::query()->whereNull('deleted_at')->find($shown->version->pdf_file_id);

        return $file === null ? null
            : $this->files->link($file, 'app.prescriptions.versions.pdf', ['prescription' => $shown->prescription->id, 'version' => $shown->version->version_no]);
    }
}
