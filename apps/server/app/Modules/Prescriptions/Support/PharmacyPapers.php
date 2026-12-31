<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Audit\AccessLogger;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Prescriptions\Documents\LineText;
use App\Modules\Prescriptions\Models\PrescriptionShare;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What an order at a pharmacy asks this module (plan-WP-22 decisions 5, 6 and 11): the newest signed version of a paper, its medicines
 * without anything else of it, and whether it still counts. The lines are read from the signed words, behind their seal.
 */
final readonly class PharmacyPapers
{
    public function __construct(
        private PatientPapers $papers,
        private PrescriptionWords $words,
        private WordsSeal $seal,
        private DosePlan $plan,
        private LineText $text,
        private RxLocks $locks,
        private AccessLogger $accessLog,
    ) {}

    /**
     * The newest version for whoever may send it: the person, or who looks after them. A caregiver reads a paper and does not send it, because
     * the yes that goes with it is not theirs to give.
     *
     * @return array{0: PharmacyPaper, 1: PersonBasis}
     *
     * @throws NotFoundHttpException
     */
    public function toSend(User $viewer, string $prescriptionId): array
    {
        [$prescription, $basis] = $this->papers->find($viewer, $prescriptionId);
        if (! PatientPapers::isOwnSide($basis)) {
            throw new NotFoundHttpException;
        }
        $version = PrescriptionVersion::query()->where('prescription_id', $prescription->id)->whereNotNull('signed_at')->orderByDesc('version_no')->first() ?? throw new NotFoundHttpException;

        return [$this->paper($version), $basis];
    }

    /** A look of somebody else than the person is a line in the access log (plan-WP-17 decision 40). */
    public function logRead(PharmacyPaper $paper, PersonBasis $basis): void
    {
        if ($basis !== PersonBasis::Own) {
            $this->accessLog->log($paper->personId, PrescriptionVersion::query()->findOrFail($paper->versionId), PersonAccess::accessBasis($basis));
        }
    }

    /** Nobody signs a change or cancels it until the transaction of the caller ends. After the person, before a partner and an order. */
    public function hold(string $prescriptionId): void
    {
        $this->locks->prescription($prescriptionId);
    }

    public function ofVersion(string $versionId): PharmacyPaper
    {
        return $this->paper(PrescriptionVersion::query()->findOrFail($versionId));
    }

    public function isValid(string $versionId): bool
    {
        return PrescriptionVersion::query()->whereKey($versionId)->where('status', 'signed')->exists();
    }

    /**
     * @param  list<string>  $versionIds
     * @return list<string> those of them that do not count any more
     */
    public function ended(array $versionIds): array
    {
        return array_values(PrescriptionVersion::query()->whereKey($versionIds)->where('status', '<>', 'signed')->pluck('id')->map(strval(...))->all());
    }

    /** The row that says which pharmacy got which version, with which yes. */
    public function shared(string $versionId, string $partnerId, string $consentRecordId, string $orderId, User $by, CarbonImmutable $at): void
    {
        PrescriptionShare::query()->create(['version_id' => $versionId, 'partner_id' => $partnerId, 'consent_record_id' => $consentRecordId, 'shared_by' => $by->id,
            'shared_at' => $at, 'service_order_id' => $orderId]);
    }

    /** @throws BrokenSeal words that nobody signed go to nobody */
    private function paper(PrescriptionVersion $version): PharmacyPaper
    {
        if (! $this->seal->holds($version)) {
            throw new BrokenSeal($version->id);
        }
        $words = $this->words->readPatient((string) $version->patient_words_enc);
        $items = CourseReminders::items($version);

        return new PharmacyPaper(
            $version->prescription_id, $version->id, (string) $version->prescription()->value('person_id'), $version->status === 'signed',
            $words->date, $words->doctorNameBn, $words->doctorNameEn, $words->bmdcNumber,
            array_map(fn (WordsLine $line, int $place): PharmacyLine => new PharmacyLine($items[$place]->id, $items[$place]->medicine_id, $this->text->name($line), $this->text->contents($line),
                $line->sentenceBn, $line->sentenceEn, $this->plan->piecesToSell($line->dose)), $words->lines, array_keys($words->lines)),
        );
    }
}
