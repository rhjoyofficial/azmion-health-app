<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Notes;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\DoctorPortal\Support\NoteWords;
use App\Modules\Prescriptions\Contracts\LockNotes;

/**
 * The end of the notes, inside the transaction that closes the consult and holds it (plan-WP-19 decision 9). When the doctor closes, the
 * notes are signed. When the office closes for the doctor, nobody signs in the doctor's name: `closed_unsigned_at` stands instead. A note
 * without a word goes.
 */
final class SignNotes implements LockNotes
{
    public function __construct(private readonly ConsultStates $consults, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    public function lock(string $consultId, string $byUserId): void
    {
        $note = ConsultNote::query()->where('consult_id', $consultId)->whereNull('signed_at')->whereNull('closed_unsigned_at')->first();
        if ($note === null) {
            return;
        }
        if (NoteWords::in($note)->isEmpty()) {
            $note->delete();

            return;
        }
        $consult = $this->consults->get($consultId);
        $now = $this->clock->now();
        $note->update($consult->closedForDoctor ? ['closed_unsigned_at' => $now] : ['signed_at' => $now, 'signed_by_doctor_id' => $consult->doctorId]);
        $this->audit->audit($consult->closedForDoctor ? 'consult.notes_closed_unsigned' : 'consult.notes_signed', $note, after: ['version_no' => $note->version_no]);
    }
}
