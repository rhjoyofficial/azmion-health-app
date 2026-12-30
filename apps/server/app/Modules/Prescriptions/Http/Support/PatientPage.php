<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Support;

use App\Core\Audit\AccessLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Prescriptions\Documents\RxDrawings;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\DosePictures;
use App\Modules\Prescriptions\Support\PictureCell;
use App\Modules\Prescriptions\Support\RxText;
use App\Modules\Prescriptions\Support\ShownPrescription;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use Illuminate\Database\Eloquent\Model;

/**
 * What the pages of the patient show of a prescription (RxPatientPaper in types/prescriptions-patient.d.ts). Only the patient's part of the
 * signed words; every address is made here, and one that this reader may not use is not there.
 */
final readonly class PatientPage
{
    public function __construct(private DosePictures $pictures, private SettingsService $settings, private AccessLogger $log, private FileStore $files) {}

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

    /** The bar "acting for" names the person of the page. Null: the own records, or a reader who acts for nobody. */
    public static function barName(PersonBasis $basis, Person $person): ?string
    {
        return in_array($basis, [PersonBasis::FamilyManager, PersonBasis::Caregiver], true) ? $person->display_name : null;
    }

    /** One line in the access log for a reading by somebody else than the person (plan-WP-17 decision 40). */
    public function logRead(PersonBasis $basis, string $personId, Model $subject): void
    {
        if ($basis !== PersonBasis::Own) {
            $this->log->log($personId, $subject, PersonAccess::accessBasis($basis));
        }
    }

    /** @return array<string, mixed> */
    public function of(ShownPrescription $shown, Person $person, string $locale): array
    {
        [$id, $version, $basis] = [$shown->prescription->id, $shown->version, $shown->basis];
        $endedAt = $version->endedAt();
        $words = WordsJson::of($shown->words);
        // The row of pictures with its words, as on the paper.
        $words['lines'] = array_map(fn (WordsLine $line, array $json): array => [...$json, 'routeText' => RxText::in($locale, 'rx_paper.route.'.$line->route),
            'cells' => array_map(self::cell(...), $this->pictures->cells($line->dose, $locale))], $shown->words->lines, $words['lines']);

        return [
            'barName' => self::barName($basis, $person),
            'listUrl' => self::listUrl($person->id),
            'person' => ['name' => $person->display_name, 'hasLogin' => $person->user_id !== null],
            'words' => $words,
            'state' => match ($version->status) {
                'signed' => 'valid', 'cancelled' => 'cancelled', default => 'replaced'
            },
            'endedOn' => $endedAt === null ? null : DhakaTime::date($endedAt),
            'cancelReason' => $version->status === 'cancelled' ? $version->cancel_reason : null,
            'newestUrl' => $shown->isNewest() ? null : self::url($id),
            'today' => $shown->today,
            'firstDay' => $shown->firstDay,
            'pdf' => ['isReady' => $version->pdf_file_id !== null, 'url' => $this->fileLink($shown)],
            'versions' => array_map(static fn (PrescriptionVersion $one): array => [
                'version' => $one->version_no, 'date' => $one->signed_at === null ? '' : DhakaTime::date($one->signed_at), 'isShown' => $one->id === $version->id,
                'url' => self::url($id, "/versions/{$one->version_no}"),
            ], $shown->versions),
            'officePhone' => $this->settings->string('brand.support_phone'),
        ];
    }

    /** The same drawing as on the paper, as plain values. @return array<string, mixed> RxCell */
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
