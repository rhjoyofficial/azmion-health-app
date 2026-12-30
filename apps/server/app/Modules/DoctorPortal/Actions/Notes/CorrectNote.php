<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Notes;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\DoctorPortal\Support\NoteState;
use App\Modules\DoctorPortal\Support\NoteWords;
use App\Modules\DoctorPortal\Support\WorkProblem;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxLocks;
use Illuminate\Support\Facades\DB;

/**
 * After the closing a note changes only as a new version with a reason, signed at once; the old one stays (plan-WP-19 decision 9). A doctor
 * who wrote nothing during the consult adds the first note here, with a reason as well. What the office closed is not corrected: nobody
 * signed it.
 */
final class CorrectNote
{
    public function __construct(
        private readonly RxAccess $access,
        private readonly RxLocks $locks,
        private readonly StillSignedIn $signedIn,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array<string, mixed>  $note  the four fields
     *
     * @throws StaleWrite corrected in another window
     * @throws WorkProblem not_closed, closed_for_doctor, nothing_written, nothing_changed
     */
    public function handle(User $doctor, string $consultId, array $note, string $reason, ?string $version): NoteState
    {
        return DB::transaction(function () use ($doctor, $consultId, $note, $reason, $version): NoteState {
            $this->access->ownConsult($doctor, $consultId);
            $this->signedIn->assert($doctor->id);
            $consult = $this->locks->consult($consultId);
            if ($consult->status !== 'closed' || $consult->closedForDoctor) {
                throw new WorkProblem($consult->status === 'closed' ? 'closed_for_doctor' : 'not_closed');
            }
            $last = ConsultNote::query()->where('consult_id', $consult->id)->orderByDesc('version_no')->first();
            if ($last !== null) {
                ETag::check('consult_notes', $last->id, $version);
            } elseif ($version !== null) {
                throw new StaleWrite;
            }
            $words = NoteWords::of($note);
            if ($words->isEmpty() || $words->equals(NoteWords::in($last))) {
                throw new WorkProblem($words->isEmpty() ? 'nothing_written' : 'nothing_changed', 422, 'subjective');
            }
            $next = ConsultNote::query()->create([
                'consult_id' => $consult->id, 'version_no' => ($last->version_no ?? 0) + 1, 'amend_reason' => $reason, ...$words->columns(),
            ]);
            $next->update(['signed_at' => $this->clock->now(), 'signed_by_doctor_id' => $consult->doctorId]);
            // The reason may name an illness, so it stays in the row alone.
            $this->audit->audit('consult.notes_corrected', $next, after: ['version_no' => $next->version_no]);

            return NoteState::now($consult);
        }, 3);
    }
}
