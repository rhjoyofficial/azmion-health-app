<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What an account gave away since a wrong move, ended when its number comes back (plan-WP-08 decision 37, the way back point
 * 8): the caregiver links it asked for, the grants it made (shares, and scopes added to an older link) and the exports nobody
 * fetched, each with its audit row. What stood before the move stands. Called in the transaction of the approval, which holds
 * the account's row. No consent is withdrawn in the owner's name: they are not here to tick anything, and a link that runs
 * out writes none either.
 */
final class GrantsSinceMove
{
    public const string REASON = 'number_returned';

    private const string TIME = 'Y-m-d H:i:s.uP';

    public function __construct(
        private readonly CaregiverLinks $links,
        private readonly RevokeAccess $revoke,
        private readonly SyncPatientSideRoles $roles,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function end(User $staff, User $account, CarbonImmutable $since): void
    {
        $this->endGivenBy($staff, $account, $since);
        $this->endExports($account, $since->format(self::TIME));
    }

    /**
     * The links and grants $giver made since then: all of them, or only those on these people.
     *
     * @param  list<string>|null  $people  person ids
     */
    public function endGivenBy(User $staff, User $giver, CarbonImmutable $since, ?array $people = null): void
    {
        $from = $since->format(self::TIME);
        $this->endLinks($staff, $giver, $from, $people);
        $grants = AccessGrant::query()->where('granted_by', $giver->id)->where('created_at', '>=', $from)->whereNull('revoked_at');
        foreach ($grants->when($people !== null, fn (Builder $of) => $of->whereIn('person_id', $people ?? []))->orderBy('id')->get() as $grant) {
            $this->revoke->handle($staff, $grant, self::REASON);
        }
    }

    /** @param  list<string>|null  $people */
    private function endLinks(User $staff, User $giver, string $from, ?array $people): void
    {
        $now = $this->clock->now();
        $links = CaregiverLink::query()->where('invited_by', $giver->id)->where('created_at', '>=', $from)->where('status', 'active');
        foreach ($links->when($people !== null, fn (Builder $of) => $of->whereIn('person_id', $people ?? []))->orderBy('id')->lockForUpdate()->get() as $link) {
            $link->forceFill(['status' => 'revoked', 'revoked_at' => $now, 'ended_by' => $staff->id, 'updated_at' => $now])->save();
            $this->audit->audit('caregiver_link.ended', $link, before: ['status' => 'active'], after: ['status' => 'revoked', 'ended_by' => $staff->id], reason: self::REASON);
            $this->links->close($staff, $link, self::REASON);
            $caregiver = User::query()->findOrFail($link->caregiver_user_id);
            $person = Person::query()->findOrFail($link->person_id);
            $values = ['caregiver' => (string) Person::query()->where('user_id', $caregiver->id)->value('display_name'), 'name' => $person->display_name];
            AccountNotices::sendAfterCommit($caregiver, 'accounts.caregiver_link_ended', $values, personId: $person->id);
            $this->roles->handle($caregiver);
        }
    }

    /** An export that waits, or lies ready and was never downloaded; the request it belongs to is cancelled when it is open. */
    private function endExports(User $account, string $from): void
    {
        $jobs = ExportJob::query()->where('requested_by', $account->id)->where('kind', 'my_data')->where('created_at', '>=', $from)
            ->whereIn('status', ['queued', 'running', 'ready'])->where('download_count', 0)->orderBy('id')->lockForUpdate()->get();
        foreach ($jobs as $job) {
            $before = $job->status;
            $job->forceFill(['status' => 'expired', 'updated_at' => $this->clock->now()])->save();
            $this->audit->audit('export.ended', $job, before: ['status' => $before], after: ['status' => 'expired'], reason: self::REASON);
            $open = DataRightsRequest::query()->where('export_job_id', $job->id)->whereIn('status', ['received', 'in_progress', 'waiting_patient'])->lockForUpdate()->get();
            foreach ($open as $request) {
                $was = $request->status;
                $request->forceFill(['status' => 'cancelled'])->save();
                $this->audit->audit('data_request.cancelled', $request, before: ['status' => $was], after: ['status' => 'cancelled'], reason: self::REASON);
            }
        }
    }
}
