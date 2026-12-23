<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\ExportJobs;
use Illuminate\Support\Facades\DB;

/**
 * `accounts.requests` (plan-WP-08 decisions 30 and 31): the data-rights requests about the person: type, status and date.
 *
 * What the asker wrote and what operations answered go in only when the person asked for it themself (the login that
 * asked is the login of the exported person). For every other request, a dependant's above all, both texts stay out:
 * a dependant can have several managers, and one of them must not read what another wrote to operations. It does not
 * matter who takes the file, so the download needs no second check (security finding of 22 Dec; narrower than the
 * wording of decision 30). Never who in operations worked on it.
 */
final class RequestsSection implements PersonDataSection
{
    public const string KEY = 'accounts.requests';

    /** The outcome of a request that was open when its person was erased. */
    public const string DELETED = 'account deleted';

    public function __construct(private readonly ExportJobs $exports, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['data_rights_requests', 'export_jobs', 'legal_holds'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $login = Person::query()->whereKey($personId)->value('user_id');
        foreach (DataRightsRequest::query()->where('person_id', $personId)->orderBy('created_at')->orderBy('id')->get() as $request) {
            $own = is_string($login) && $request->requested_by === $login;
            $part->line('request', SectionPart::word('type.'.$request->type), SectionPart::word('status.'.$request->status), SectionPart::day($request->created_at), $own ? $request->details_enc : null);
            $part->line('outcome', $own ? $request->outcome_enc : null);
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $open = DataRightsRequest::query()->where('person_id', $personId)->whereKeyNot($ctx->run->ruleValue)->whereIn('status', DataRequests::OPEN)
            ->orderBy('id')->lockForUpdate()->get();
        // First what the person and staff typed in every request, then our own words: `account deleted` on the ones that end
        // here, and the outcome of the deletion itself, which ErasedRecord writes when all sections are done.
        $emptied = ErasureLog::anonymise($ctx, 'data_rights_requests', <<<'SQL'
            UPDATE data_rights_requests SET details_enc = NULL, outcome_enc = NULL
            WHERE person_id = ? AND (details_enc IS NOT NULL OR outcome_enc IS NOT NULL) RETURNING id
            SQL, [$personId]);
        foreach ($open as $request) {
            $before = $request->status;
            $request->refresh()->forceFill(['status' => 'cancelled', 'outcome_enc' => self::DELETED, 'closed_at' => $this->clock->now()])->save();
            $this->audit->audit('data_request.cancelled', $request, before: ['status' => $before], after: ['status' => 'cancelled'], reason: 'person_erased');
        }
        $holds = DB::table('legal_holds as h')->leftJoin('consults as c', 'c.id', '=', 'h.consult_id')
            ->where(fn ($hold) => $hold->where('h.person_id', $personId)->orWhere('c.person_id', $personId))->count();

        return (new ErasureReport)
            ->anonymised('data_rights_requests', $emptied, ['details_enc', 'outcome_enc'])
            ->kept('data_rights_requests', DB::table('data_rights_requests')->where('person_id', $personId)->count(), 'proof that the right was served, retention.data_rights.years, plan-WP-08 decision 33 (R20)')
            ->kept('export_jobs', $this->exports->endAllOf($personId), 'expired and without a file, retention.exports.days, plan-WP-08 decisions 31 and 33 (R20)')
            ->kept('legal_holds', $holds, 'released holds on the person or a consult are the legal record; the reasons staff typed stay as typed, plan-WP-08 decisions 31 and 34')
            ->files($this->exports->liveFilesOf($personId));
    }
}
