<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Notes;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\DoctorPortal\Support\NoteState;
use App\Modules\DoctorPortal\Support\NoteWords;
use App\Modules\DoctorPortal\Support\WorkProblem;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxLocks;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the notes of a consult while the doctor writes them (plan-WP-19 decision 9). The page sends all four fields with the version it
 * knows; an older window is refused and reads what stands here now. The consult is held, so closing and saving run one after the other.
 *
 * Also the door for WP-20: a draft of the AI the doctor has taken over comes in here, with its id.
 */
final class SaveNote
{
    public function __construct(
        private readonly RxAccess $access,
        private readonly RxLocks $locks,
        private readonly StillSignedIn $signedIn,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $note  the four fields; `ai_draft_id` only when the words come from a draft: without the key the old one stays
     * @param  string|null  $version  the version the page knows; null: it knows of no note
     *
     * @throws StaleWrite saved in another window
     * @throws WorkProblem closed, draft_unknown
     */
    public function handle(User $doctor, string $consultId, array $note, ?string $version): NoteState
    {
        return DB::transaction(function () use ($doctor, $consultId, $note, $version): NoteState {
            $this->access->ownConsult($doctor, $consultId);
            $this->signedIn->assert($doctor->id);
            $consult = $this->locks->consult($consultId);
            if ($consult->status === 'closed') {
                throw new WorkProblem('closed');
            }
            $words = NoteWords::of($note);
            $row = ConsultNote::query()->where('consult_id', $consult->id)->whereNull('signed_at')->first();
            if ($row !== null) {
                ETag::check('consult_notes', $row->id, $version);
            } elseif ($version !== null) {
                throw new StaleWrite;
            } elseif ($words->isEmpty()) {
                return NoteState::now($consult);
            }
            $draft = array_key_exists('ai_draft_id', $note) ? ['ai_draft_id' => self::draftOf($consult->id, $note['ai_draft_id'])] : [];
            if ($row === null) {
                $row = ConsultNote::query()->create(['consult_id' => $consult->id, 'version_no' => 1, ...$words->columns(), ...$draft]);
                // Once, not at every pause of the hand; the words are never in it.
                $this->audit->audit('consult.notes_begun', $row, after: ['version_no' => 1]);
            } else {
                // The time of the row belongs to ETag::touch() alone.
                $row->timestamps = false;
                $row->update([...$words->columns(), ...$draft]);
            }
            ETag::touch('consult_notes', $row->id);

            return NoteState::now($consult);
        }, 3);
    }

    /** A draft of another consult, or none at all, is one answer. */
    private static function draftOf(string $consultId, mixed $draftId): ?string
    {
        if ($draftId === null) {
            return null;
        }

        return is_string($draftId) && DB::table('ai_drafts')->where('id', $draftId)->where('consult_id', $consultId)->exists()
            ? $draftId : throw new WorkProblem('draft_unknown', 422, 'ai_draft_id');
    }
}
