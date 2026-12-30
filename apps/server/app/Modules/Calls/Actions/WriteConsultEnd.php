<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\ConsultState;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Writes the end of a consult into its row (plan-WP-17 decision 24). The rules of the end stand in the Prescriptions module, in
 * ConsultClosing, and nobody else calls this: whoever closes comes through there, inside a transaction that holds the consult.
 */
final readonly class WriteConsultEnd
{
    public function __construct(private AuditLogger $audit, private Clock $clock) {}

    /**
     * @param  'signed'|'no_prescription'|'unable_to_complete'  $kind
     * @param  string|null  $reason  for us and the doctor; the patient never reads it
     * @param  bool  $isChecklistDone  an open point keeps the time empty: nobody invents that it was done
     */
    public function handle(string $consultId, string $kind, ?string $reason, string $byUserId, bool $forDoctor, bool $isChecklistDone, CarbonImmutable $followupUntil): ConsultState
    {
        $consult = Consult::query()->findOrFail($consultId);
        if ($consult->status !== 'ended') {
            throw new LogicException('only a consult whose call is over can be closed');
        }
        $now = $this->clock->now();
        $consult->forceFill([
            'status' => 'closed', 'closed_at' => $now, 'close_kind' => $kind, 'closed_by' => $byUserId, 'closed_for_doctor' => $forDoctor,
            'close_reason_enc' => $reason, 'checklist_done_at' => $isChecklistDone ? $now : null, 'followup_window_until' => $followupUntil,
        ])->save();
        $this->audit->audit('consult.closed', $consult, ['status' => 'ended'], ['status' => 'closed', 'close_kind' => $kind, 'closed_for_doctor' => $forDoctor]);

        return ConsultState::of($consult);
    }
}
