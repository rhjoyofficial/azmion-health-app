<?php

declare(strict_types=1);

namespace App\Modules\Payments\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Payments\Models\RefundRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `payments.money` (plan-WP-13 decision 48). Built so far: the refund requests. Payments, refunds, wallet, dues and papers join it with
 * the last group of 13a; until then their rows in the person-data map are not `implemented`, and an account with money is not deleted.
 *
 * The words of a request go into the copy of whoever wrote them, our answer into the copy of the payer. What a colleague noted for a
 * payer is not in it, as with the other requests (RequestsSection). Both texts go with the account of the payer, and the row stays with
 * the money. What a colleague wrote for a payer is office work: it stays with the payer's request when the colleague is deleted.
 */
final class MoneySection implements PersonDataSection
{
    public const string KEY = 'payments.money';

    /** Stands where words stood: the database wants a reason on every request. */
    public const string ERASED = '(erased)';

    private const string RECORD = 'part of the money records, retention.finance.years, plan-WP-13 decision 48';

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['refund_requests'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $login = DB::table('persons')->where('id', $personId)->value('user_id');
        foreach (is_string($login) ? $this->of($login)->orderBy('created_at')->orderBy('id')->get() : [] as $request) {
            $part->line('refund_request', SectionPart::day($request->created_at), SectionPart::word("refund_request.{$request->status}"), $request->asked_by === $login ? $request->reason : null);
            $part->line('refund_request_answer', $request->for_user_id === $login ? $request->answer : null);
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        if ($ctx->userId === null) {
            return new ErasureReport;
        }
        $emptied = ErasureLog::anonymise($ctx, 'refund_requests', <<<'SQL'
            UPDATE refund_requests SET reason = ?, answer = CASE WHEN answer IS NULL THEN NULL ELSE ? END
            WHERE for_user_id = ? AND (reason <> ? OR answer <> ?) RETURNING id
            SQL, [self::ERASED, self::ERASED, $ctx->userId, self::ERASED, self::ERASED]);

        return (new ErasureReport)
            ->anonymised('refund_requests', $emptied, ['reason', 'answer'])
            ->kept('refund_requests', $this->of($ctx->userId)->count(), self::RECORD);
    }

    /** @return Builder<RefundRequest> */
    private function of(string $login): Builder
    {
        return RefundRequest::query()->where(static fn (Builder $query) => $query->where('asked_by', $login)->orWhere('for_user_id', $login));
    }
}
