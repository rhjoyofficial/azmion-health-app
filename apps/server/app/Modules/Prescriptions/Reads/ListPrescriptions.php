<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Support\CourseDays;
use App\Modules\Prescriptions\Support\PatientPapers;
use App\Modules\Prescriptions\Support\PrescriptionWords;

/** The signed prescriptions of a person for one reader, the newest first (plan-WP-17 decision 36). */
final readonly class ListPrescriptions
{
    public function __construct(private PatientPapers $papers, private PrescriptionWords $words, private CourseDays $days, private Clock $clock) {}

    /** @return Paginated<array{id: string, number: string, date: string, status: 'valid'|'cancelled', doctorNameBn: string, doctorNameEn: string, medicines: int, isRunning: bool}> */
    public function handle(User $viewer, string $personId, ListQuery $list): Paginated
    {
        $page = $list->defaultSort('-created_at')->cursor($this->papers->of($viewer, $personId)->with('currentVersion.start'));
        $today = DhakaTime::date($this->clock->now());

        /** @return array{id: string, number: string, date: string, status: 'valid'|'cancelled', doctorNameBn: string, doctorNameEn: string, medicines: int, isRunning: bool} */
        $row = function (Prescription $one) use ($today): array {
            $words = $this->words->readPatient((string) $one->currentVersion?->patient_words_enc);
            $end = $this->days->end($words, $one->currentVersion?->start?->starts_on->toDateString());

            return [
                'id' => $one->id, 'number' => $one->number, 'date' => $words->date, 'status' => $one->status === 'cancelled' ? 'cancelled' : 'valid',
                'doctorNameBn' => $words->doctorNameBn, 'doctorNameEn' => $words->doctorNameEn, 'medicines' => count($words->lines),
                'isRunning' => $one->status !== 'cancelled' && $words->lines !== [] && ($end === null || $end >= $today),
            ];
        };

        return $page->through($row);
    }
}
