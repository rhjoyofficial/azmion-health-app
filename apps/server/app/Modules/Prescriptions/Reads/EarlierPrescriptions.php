<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Prescriptions\Checks\RunningLine;
use App\Modules\Prescriptions\Http\Support\WordsJson;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\RunningMedicines;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The signed prescriptions of a patient, for the doctor of a consult (plan-WP-19 decision 7). What the person hides from this doctor is
 * left out in the query: the prescription itself, and every one of a consult that is hidden. Whoever asks has asked for the consult.
 */
final readonly class EarlierPrescriptions
{
    public function __construct(
        private PrivacyFilter $privacy,
        private RunningMedicines $running,
        private PrescriptionWords $words,
        private BookedWith $doctors,
        private AccessLogger $access,
        private Clock $clock,
    ) {}

    /** @return Paginated<array<string, mixed>> the newest first */
    public function page(User $doctor, string $personId, ListQuery $list): Paginated
    {
        $page = $list->defaultSort('-created_at')->cursor($this->visible($doctor, $personId)
            ->with(['currentVersion', 'currentVersion.items' => static fn ($items) => $items->orderBy('sort')]));
        $names = $this->doctors->doctors(array_values(array_unique(array_map(static fn (Prescription $one): string => $one->doctor_id, $page->data))));

        return $page->through(static fn (Prescription $one): array => self::row($one, $names[$one->doctor_id]['name'] ?? null));
    }

    /** @return array<string, mixed> */
    private static function row(Prescription $one, ?string $doctor): array
    {
        return [
            'id' => $one->id, 'number' => $one->number, 'on' => DhakaTime::date($one->currentVersion->signed_at ?? $one->created_at),
            'doctor' => $doctor, 'diagnosis' => $one->currentVersion?->diagnosis_enc,
            'medicines' => array_values($one->currentVersion?->items->map(static fn (PrescriptionItem $item): string => $item->name_snapshot)->all() ?? []),
        ];
    }

    /** @return list<array{name: string, number: string}> the medicines of Dorodi that still run */
    public function running(User $doctor, string $personId): array
    {
        return array_map(static fn (RunningLine $line): array => ['name' => $line->name, 'number' => $line->number],
            $this->running->visibleTo($doctor->id, $personId, null, DhakaTime::date($this->clock->now())));
    }

    /**
     * One of them as it was signed, with its line in the access log.
     *
     * @param  string|null  $emergencyAccessId  the emergency that opens it; null: a consult
     * @return array<string, mixed>
     */
    public function open(User $doctor, string $personId, string $prescriptionId, ?string $emergencyAccessId = null): array
    {
        $one = $this->visible($doctor, $personId)->with('currentVersion')->whereKey($prescriptionId)->first() ?? throw new NotFoundHttpException;
        $this->access->log($personId, $one, $emergencyAccessId === null ? AccessBasis::Consult : AccessBasis::Emergency, $emergencyAccessId);

        return ['number' => $one->number, 'words' => WordsJson::of($this->words->readPatient((string) $one->currentVersion?->patient_words_enc))];
    }

    /** @return Builder<Prescription> */
    private function visible(User $doctor, string $personId): Builder
    {
        /** @var Builder<Prescription> */
        return Prescription::query()->whereIn('prescriptions.status', ['signed', 'amended'])
            ->whereNotIn('prescriptions.consult_id', $this->privacy->hiddenFromDoctor($doctor->id, $personId, HiddenItemType::Consult))
            ->withoutHiddenFor($doctor, $personId);
    }
}
