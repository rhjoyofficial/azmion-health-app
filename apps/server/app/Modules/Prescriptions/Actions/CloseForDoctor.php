<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Payments\Contracts\RefundDoor;
use App\Modules\Prescriptions\Actions\Drafts\DropDraft;
use App\Modules\Prescriptions\Support\ConsultClosing;
use App\Modules\Prescriptions\Support\ConsultNotices;
use App\Modules\Prescriptions\Support\OwnSide;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Prescriptions\Support\WritingRules;
use Illuminate\Support\Facades\DB;

/**
 * A supervisor or the medical lead closes a consult the doctor cannot or does not sign (plan-WP-17 decision 24). Nobody signs for another
 * doctor: the draft is thrown away, the patient gets the part back that the setting says, and may book anew. The booking is taken before the
 * consult, because the refund writes it. Nobody does it for their own side: then the medical lead decides.
 */
final class CloseForDoctor
{
    public function __construct(
        private readonly ConsultStates $consults,
        private readonly RxLocks $locks,
        private readonly StillSignedIn $signedIn,
        private readonly OwnSide $sides,
        private readonly WritingRules $rules,
        private readonly DropDraft $drafts,
        private readonly ConsultClosing $closing,
        private readonly RefundDoor $refunds,
        private readonly SettingsService $settings,
        private readonly ConsultNotices $notices,
    ) {}

    /**
     * The route asks the right and the fresh second step.
     *
     * @throws RxProblem office_decides: the own consult, or one of the own side
     */
    public function handle(User $by, string $consultId, string $reason): ConsultState
    {
        $row = $this->consults->get($consultId);

        return DB::transaction(function () use ($by, $row, $reason): ConsultState {
            $this->locks->person($row->personId);
            $this->signedIn->assert($by->id);
            $this->locks->booking($row->bookingId);
            $consult = $this->locks->consult($row->id);
            if ($this->sides->isOwn($by, $consult)) {
                throw new RxProblem('office_decides');
            }
            if ($consult->status === 'closed' && $consult->closedForDoctor) {
                return $consult;
            }
            $living = $this->rules->living($consult->id);
            $closed = $this->closing->close($consult, 'unable_to_complete', $reason, $by->id, forDoctor: true);
            if ($living !== null) {
                $this->drafts->handle($this->locks->prescription($living->id));
            }
            $part = $this->settings->int('refunds.not_enough_service_bp');
            if ($part > 0) {
                $this->refunds->owe($consult->bookingId, $part, 'call_not_enough');
            }
            $this->notices->closedForDoctor($closed);

            return $closed;
        }, 3);
    }
}
