<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Patient;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use App\Modules\Prescriptions\Support\PatientPapers;
use App\Modules\Prescriptions\Support\PrescriptionNotices;
use App\Modules\Prescriptions\Support\PrivateNote;
use App\Modules\Prescriptions\Support\PrivateNotes;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The two answers to "this may not go together with a medicine you keep private" (plan-WP-17 decision 17): "I have read this", by whoever may
 * see both medicines, and "Show it to this doctor", by the person or a manager of the family. For everybody else there is no such note: 404,
 * as for an id that never was.
 */
final readonly class AnswerPrivateNote
{
    public function __construct(
        private PatientPapers $papers,
        private PrivateNotes $notes,
        private PersonGuard $guard,
        private StillSignedIn $signedIn,
        private RxLocks $locks,
        private PrescriptionNotices $notices,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /** From now on the bell of this line may ring. Who read it and when is written once. */
    public function read(User $by, string $noteId): void
    {
        $this->answer($by, $noteId, false, function (PrescriptionPrivateConflict $row) use ($by): void {
            if ($row->read_at === null) {
                $row->update(['read_at' => $this->clock->now(), 'read_by' => $by->id, 'updated_at' => $this->clock->now()]);
            }
        });
    }

    /** This one medicine is told to the doctor who signed; the hiding stays as it is for everybody else. */
    public function show(User $by, string $noteId): void
    {
        $this->answer($by, $noteId, true, function (PrescriptionPrivateConflict $row, Prescription $prescription) use ($by): void {
            if ($row->shown_to_doctor_at !== null) {
                return;
            }
            $now = $this->clock->now();
            // Who shows it has read it.
            $row->update(['shown_to_doctor_at' => $now, 'updated_at' => $now, ...($row->read_at === null ? ['read_at' => $now, 'read_by' => $by->id] : [])]);
            $this->audit->audit('prescription.hidden_medicine_shown', $row, ['shown' => false], ['shown' => true]);
            $this->notices->shownToDoctor($prescription, $row->item_id);
        });
    }

    /** @param  callable(PrescriptionPrivateConflict, Prescription): void  $do */
    private function answer(User $by, string $noteId, bool $ownSideOnly, callable $do): void
    {
        [$personId, $prescriptionId] = $this->visible($by, $noteId, $ownSideOnly);
        DB::transaction(function () use ($by, $noteId, $ownSideOnly, $personId, $prescriptionId, $do): void {
            $this->guard->hold($personId);
            $this->signedIn->assert($by->id);
            // Asked again behind the lock: somebody may have hidden more, or taken the right away.
            $this->visible($by, $noteId, $ownSideOnly);
            $prescription = $this->locks->prescription($prescriptionId);
            $row = PrescriptionPrivateConflict::query()->findOrFail(strtolower($noteId));
            if ($prescription->status === 'cancelled' || ! DB::table('prescription_items')->where('id', $row->item_id)->where('version_id', $prescription->current_version_id)->exists()) {
                throw new RxProblem('paper_not_valid');
            }
            $do($row, $prescription);
        }, 3);
    }

    /** @return array{0: string, 1: string} person and prescription */
    private function visible(User $by, string $noteId, bool $ownSideOnly): array
    {
        $line = Str::isUuid($noteId) ? DB::table('prescription_private_conflicts as n')->join('prescription_items as i', 'i.id', '=', 'n.item_id')
            ->join('prescription_versions as v', 'v.id', '=', 'i.version_id')->where('n.id', strtolower($noteId))->first(['v.id', 'v.prescription_id']) : null;
        if ($line === null) {
            throw new NotFoundHttpException;
        }
        [$prescription, $basis] = $this->papers->find($by, (string) $line->prescription_id);
        $isThere = $this->notes->of($by, $prescription->person_id, (string) $line->id)->contains(static fn (PrivateNote $note): bool => $note->id === strtolower($noteId));
        if (! $isThere || ($ownSideOnly && ! PatientPapers::isOwnSide($basis)) || $basis === PersonBasis::Shared) {
            throw new NotFoundHttpException;
        }

        return [$prescription->person_id, $prescription->id];
    }
}
