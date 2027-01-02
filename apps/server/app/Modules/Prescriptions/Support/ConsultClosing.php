<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Actions\WriteConsultEnd;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Prescriptions\Contracts\CallFacts;
use App\Modules\Prescriptions\Contracts\LockNotes;
use App\Modules\Prescriptions\Events\ConsultClosed;
use Illuminate\Support\Facades\DB;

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
        private readonly WriteConsultEnd $end,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'signed'|'no_prescription'|'unable_to_complete'  $kind
     * @param  string|null  $reason  for us and the doctor; the patient never reads it
     *
     * @throws RxProblem call_running, closed_already, reason_missing
     */
    public function close(ConsultState $consult, string $kind, ?string $reason, string $byUserId, bool $forDoctor = false): ConsultState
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
        $closed = $this->end->handle($consult->id, $kind, $reason === '' ? null : $reason, $byUserId, $forDoctor,
            isChecklistDone: $open === [] && $kind !== 'unable_to_complete', followupUntil: $now->addDays($this->settings->int('followup.report_window_days')));
        $this->notes->lock($consult->id, $byUserId);
        $id = $consult->id;
        DB::afterCommit(static fn () => ConsultClosed::dispatch($id, $now));

        return $closed;
    }
}
