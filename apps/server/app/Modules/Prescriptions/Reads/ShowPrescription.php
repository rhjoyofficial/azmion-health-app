<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\BrokenSeal;
use App\Modules\Prescriptions\Support\PatientPapers;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\ShownPrescription;
use App\Modules\Prescriptions\Support\TodayLines;
use App\Modules\Prescriptions\Support\WordsSeal;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One signed prescription for the patient's side, drawn from the signed words alone (plan-WP-17 decisions 20 and 36). The three facts, the
 * warnings and who asked what are not read here, so no page, no phone and no other program behind this door can show them.
 */
final readonly class ShowPrescription
{
    public function __construct(
        private PatientPapers $papers,
        private PrescriptionWords $words,
        private WordsSeal $seal,
        private TodayLines $today,
        private Clock $clock,
    ) {}

    /**
     * @param  int|null  $versionNo  null: the newest signed one
     *
     * @throws BrokenSeal words that nobody signed are shown to nobody
     */
    public function handle(User $viewer, string $prescriptionId, ?int $versionNo = null): ShownPrescription
    {
        [$prescription, $basis] = $this->papers->find($viewer, $prescriptionId);
        $signed = PrescriptionVersion::query()->where('prescription_id', $prescription->id)->whereNotNull('signed_at')->with('start')->orderByDesc('version_no')->get();
        $newest = $signed->first() ?? throw new NotFoundHttpException;
        $version = $versionNo === null ? $newest : $signed->firstWhere('version_no', $versionNo) ?? throw new NotFoundHttpException;
        if (! $this->seal->holds($version)) {
            throw new BrokenSeal($version->id);
        }
        $words = $this->words->readPatient((string) $version->patient_words_enc);
        $firstDay = $version->start?->starts_on->toDateString();

        return new ShownPrescription(
            $prescription, $version, $basis, $words, $firstDay,
            // Of a paper that does not count any more nobody takes anything today.
            $version->status === 'signed' ? $this->today->of($words, $firstDay, DhakaTime::date($this->clock->now())) : [],
            array_values($signed->all()),
        );
    }
}
