<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Modules\DoctorPortal\Models\ConsultNote;

/** The newest note of a consult, for the count of what the doctor made of the proposals of the AI (WP-20). HEALTH DATA: never in a log. */
final class FinalNote
{
    /** @return array{id: string, words: array{subjective: string, objective: string, assessment: string, plan: string}}|null null: there is none */
    public function of(string $consultId): ?array
    {
        $note = ConsultNote::query()->where('consult_id', $consultId)->orderByDesc('version_no')->first();

        return $note === null ? null : ['id' => $note->id, 'words' => NoteWords::in($note)->toArray()];
    }
}
