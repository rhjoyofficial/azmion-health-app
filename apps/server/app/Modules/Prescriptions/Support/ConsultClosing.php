<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Contracts\CallFacts;
use App\Modules\Prescriptions\Contracts\LockNotes;
use App\Modules\Prescriptions\Events\ConsultClosed;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;
use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;

/**
 * Writes the end of a consult (plan-WP-17 decision 24). Nobody else writes `closed_at`, `close_kind` and `followup_window_until`. It is
 * called inside the transaction of whoever closes, with the consult held by RxLocks. Closing moves no money.
 */
final class ConsultClosing
{
    public function __construct(
        private readonly CallFacts $calls,
        private readonly LockNotes $notes,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'signed'|'no_prescription'|'unable_to_complete'  $kind
     * @param  string|null  $reason  for us and the doctor; the patient never reads it
     *
     * @throws RxProblem call_running, closed_already, reason_missing
     */
    public function close(Consult $consult, string $kind, ?string $reason, string $byUserId, bool $forDoctor = false): void
    {
        if ($consult->status !== 'ended') {
            throw new RxProblem($consult->status === 'closed' ? 'closed_already' : 'call_running');
        }
        $reason = trim((string) $reason);
        $open = $this->calls->openPoints($consult->id);
        if ($reason === '' && ($kind !== 'signed' || $open !== [])) {
            throw new RxProblem('reason_missing', 422, 'closeReason', ['openPoints' => $open]);
        }
        $now = $this->clock->now();
        $consult->forceFill([
            'status' => 'closed', 'closed_at' => $now, 'close_kind' => $kind, 'closed_by' => $byUserId, 'closed_for_doctor' => $forDoctor,
            'close_reason_enc' => $reason === '' ? null : $reason,
            // An open point keeps the time empty: nobody invents that it was done.
            'checklist_done_at' => $open === [] && $kind !== 'unable_to_complete' ? $now : null,
            'followup_window_until' => $now->addDays($this->settings->int('followup.report_window_days')),
        ])->save();
        $this->notes->lock($consult->id, $byUserId);
        $this->audit->audit('consult.closed', $consult, ['status' => 'ended'], ['status' => 'closed', 'close_kind' => $kind, 'closed_for_doctor' => $forDoctor]);
        $id = $consult->id;
        DB::afterCommit(static fn () => ConsultClosed::dispatch($id, $now));
    }
}
