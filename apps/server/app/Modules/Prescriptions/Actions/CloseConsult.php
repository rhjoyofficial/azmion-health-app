<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Prescriptions\Actions\Drafts\DropDraft;
use App\Modules\Prescriptions\Support\ConsultClosing;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Prescriptions\Support\WritingRules;
use Illuminate\Support\Facades\DB;

/** The doctor closes the own consult without a prescription (plan-WP-17 decision 24). Not `mayPractise`: ending something is always allowed. */
final class CloseConsult
{
    public function __construct(
        private readonly RxAccess $access,
        private readonly RxLocks $locks,
        private readonly StillSignedIn $signedIn,
        private readonly WritingRules $rules,
        private readonly DropDraft $drafts,
        private readonly ConsultClosing $closing,
    ) {}

    /** @param  'no_prescription'|'unable_to_complete'  $kind */
    public function handle(User $doctor, string $consultId, string $kind, string $reason): Consult
    {
        $row = $this->access->ownConsult($doctor, $consultId);

        return DB::transaction(function () use ($doctor, $row, $kind, $reason): Consult {
            $this->locks->person($row->person_id);
            $this->signedIn->assert($doctor->id);
            $consult = $this->locks->consult($row->id);
            // A second tap finds the end it has written.
            if ($consult->status === 'closed' && $consult->close_kind === $kind && $consult->closed_by === $doctor->id) {
                return $consult;
            }
            // Whether the call gave care decides over the money: without that outcome it is for the office.
            if ($kind === 'unable_to_complete' && $consult->service_outcome !== 'not_enough') {
                throw new RxProblem('office_decides');
            }
            $living = $this->rules->living($consult->id);
            $this->closing->close($consult, $kind, $reason, $doctor->id);
            if ($living !== null) {
                $this->drafts->handle($this->locks->prescription($living->id));
            }

            return $consult;
        }, 3);
    }
}
