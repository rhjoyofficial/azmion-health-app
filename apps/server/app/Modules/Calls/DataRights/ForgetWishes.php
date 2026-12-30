<?php

declare(strict_types=1);

namespace App\Modules\Calls\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ErasureRun;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\LegalHolds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The free words of the requests for a recording at a deletion (plan-WP-16 decision 36). About the consults of the deleted person all words
 * go, whoever wrote them, and what is open is closed. About the consult of somebody else only the words that the deleted person wrote go,
 * and not while a legal hold stands on that other patient: then they go when the hold ends.
 */
final class ForgetWishes
{
    public function ofErasure(string $personId, ErasureContext $ctx, ErasureReport $report): void
    {
        $about = ErasureLog::anonymise($ctx, 'recording_requests', <<<'SQL'
            UPDATE recording_requests SET reason_enc = NULL, decision_reason = NULL, updated_at = now(),
                status = CASE status WHEN 'requested' THEN 'rejected' WHEN 'approved' THEN 'closed' WHEN 'delivered' THEN 'closed' ELSE status END,
                closed_at = CASE WHEN status IN ('approved', 'delivered') THEN now() ELSE closed_at END
            WHERE recording_id = ANY (ARRAY(SELECT r.id FROM recordings r JOIN consults c ON c.id = r.consult_id WHERE c.person_id = ?))
              AND (reason_enc IS NOT NULL OR decision_reason IS NOT NULL OR status IN ('requested', 'approved', 'delivered')) RETURNING id
            SQL, [$personId]);
        $report->anonymised('recording_requests', $about, ['reason_enc', 'decision_reason']);
        if ($ctx->userId === null) {
            return;
        }
        $report->anonymised('recording_requests', $this->wordsOf($ctx->userId, $ctx), ['reason_enc']);
        $held = DB::table('recording_requests')->where('requested_by', $ctx->userId)->whereNotNull('reason_enc')->count();
        if ($held > 0) {
            $report->kept('recording_requests', $held, 'a legal hold on the patient of that consult');
        }
    }

    /** Every hour: the words of deleted people whose hold is over. How many went. */
    public function afterHolds(): int
    {
        $gone = 0;
        $left = DB::table('recording_requests as w')->join('users as u', 'u.id', '=', 'w.requested_by')->join('persons as p', 'p.user_id', '=', 'u.id')
            ->where('u.status', 'erased')->whereNotNull('w.reason_enc')->distinct()->limit(100)->get(['u.id as user_id', 'p.id as person_id']);
        foreach ($left as $one) {
            $gone += DB::transaction(function () use ($one): int {
                $run = new ErasureRun(ErasureLog::TRIGGER, ErasureLog::RULE, 'legal hold ended', (string) Str::uuid7(), (string) $one->person_id);

                return $this->wordsOf((string) $one->user_id, new ErasureContext($run, (string) $one->person_id, (string) $one->user_id));
            }, 3);
        }

        return $gone;
    }

    private function wordsOf(string $userId, ErasureContext $ctx): int
    {
        return ErasureLog::anonymise($ctx, 'recording_requests', 'UPDATE recording_requests w SET reason_enc = NULL, updated_at = now()
            FROM recordings r JOIN consults c ON c.id = r.consult_id
            WHERE r.id = w.recording_id AND w.requested_by = ? AND w.reason_enc IS NOT NULL AND NOT '.LegalHolds::sql('c.person_id').' RETURNING w.id', [$userId]);
    }
}
