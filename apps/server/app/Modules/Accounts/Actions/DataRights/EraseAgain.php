<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\AgainOutcome;
use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Accounts\Support\Erasure\DeletionLocks;
use App\Modules\Accounts\Support\Erasure\ErasedRecord;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Foundation\Actions\TombstoneLogin;
use Carbon\CarbonImmutable;

/**
 * The erasure of somebody who was erased already, after the database came back from a copy (plan-WP-25 decision 14). Everything was asked and
 * waited for the first time: the wait, the last notice, the stops. The log outside the database is the witness. So this asks for none of it
 * again, and whom it erases gets no text. Two questions stay: the legal hold, and what of theirs is open in the copy, like an order that runs. Then they wait as
 * before the erasure: switched off, seen by nobody, until the ordinary run erases them. Nobody can keep the record any more: they have read that it is
 * deleted. A copy older than their acceptance has nobody who said yes and
 * no day; the admin who opens the app says yes then, and the wait begins anew, because the database gives nobody less than fourteen days. That is told
 * once by a text with the new last day, however often the replay runs, and once more by the last notice.
 *
 * The request in the copy may be at any earlier step, or not be there yet. It ends as "done" when the copy holds the whole way to it, else as
 * "cancelled", with what was erased written in it: the database lets no request be done without its last notice, and none is invented here.
 */
final class EraseAgain implements ErasesAgain
{
    public function __construct(
        private readonly DeletionLocks $locks,
        private readonly LegalHolds $holds,
        private readonly DeletionChecks $checks,
        private readonly AcceptDeletion $accept,
        private readonly ErasedRecord $record,
        private readonly TombstoneLogin $login,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function type(): string
    {
        return 'persons';
    }

    /** Not MergedProfile::RULE: that profile moved into another one, and in the copy it still has the login of somebody who lives. */
    public function rules(): array
    {
        return [ErasureLog::RULE];
    }

    /** Nothing: the lines of an erased person carry the person, and each of them was erased in a run of their own. */
    public function hangsOn(string $recordId): array
    {
        $login = Person::query()->whereKey($recordId)->value('user_id');

        return is_string($login) ? ['users' => [$login]] : [];
    }

    public function eraseAgain(string $recordId, ErasureRun $run, ?User $confirmedBy): AgainOutcome
    {
        return $this->locks->transaction(function () use ($recordId, $run, $confirmedBy): AgainOutcome {
            $person = $this->locks->around($recordId);
            if ($person->erased_at !== null) {
                return AgainOutcome::buried();
            }
            if ($this->holds->blocks($person->id)) {
                return AgainOutcome::held();
            }
            $live = DataRightsRequest::query()->where('person_id', $person->id)->where('type', 'deletion')->whereIn('status', DataRequests::LIVE)->lockForUpdate()->first();
            $open = $this->checks->openThingsOf($person);
            if ($open !== []) {
                if ($confirmedBy !== null) {
                    $this->letWait($person, $live, $confirmedBy);
                }

                return AgainOutcome::waiting(implode(', ', $open));
            }

            $request = $live ?? $this->own($person);
            $user = $person->user_id === null ? null : User::query()->findOrFail($person->user_id);
            $ours = new ErasureRun($run->trigger, $run->ruleKey, $request->id, $run->jobRunId, $user === null ? null : $person->id);
            $this->record->erase($request, $person, new ErasureContext($ours, $person->id, $user?->id));
            if ($user !== null) {
                $this->login->handle($user, $ours);
            }
            $now = $this->clock->now();
            $request->forceFill(['status' => $this->wentTheWholeWay($request, $now) ? 'done' : 'cancelled', 'closed_at' => $now])->save();

            return AgainOutcome::buried();
        });
    }

    /** Whoever waits after this has a request that nobody can keep or take back, whatever stood in the copy. */
    private function letWait(Person $person, ?DataRightsRequest $live, User $confirmedBy): void
    {
        if ($live?->status === 'switched_off') {
            $this->markAsRestored($live);

            return;
        }
        if ($live !== null) {
            $this->close($live);
        }
        $this->accept->again($confirmedBy, $person, $this->own($person));
    }

    /** Accepted already in the copy: who said yes and the last day stay as they are, only the way back ends. */
    private function markAsRestored(DataRightsRequest $live): void
    {
        $before = (string) $live->getAttribute('origin');
        if ($before === DataRequests::RESTORE) {
            return;
        }
        $live->forceFill(['origin' => DataRequests::RESTORE])->save();
        $this->audit->audit('deletion.restored', $live, before: ['origin' => $before], after: ['origin' => DataRequests::RESTORE]);
    }

    /**
     * A request of its own kind. Nobody asked for it, so nobody's right to ask can be lost (DataRequests::askerRight), and nobody can keep the record:
     * the person has long read that it is deleted.
     */
    private function own(Person $person): DataRightsRequest
    {
        return DataRightsRequest::query()->create([
            'person_id' => $person->id, 'requested_by' => SystemActor::ID, 'type' => 'deletion', 'status' => 'received', 'origin' => DataRequests::RESTORE, 'due_at' => $this->clock->now(),
        ])->refresh();
    }

    /** The request that was open in the copy went its way before the loss; ours takes its place. */
    private function close(DataRightsRequest $live): void
    {
        $before = $live->status;
        $live->forceFill(['status' => 'cancelled'])->save();
        $this->audit->audit('data_request.cancelled', $live, before: ['status' => $before], after: ['status' => 'cancelled'], reason: DataRequests::RESTORE);
    }

    private function wentTheWholeWay(DataRightsRequest $request, CarbonImmutable $now): bool
    {
        return $request->status === 'switched_off' && $request->stopped_at === null && $request->erase_after !== null && $request->last_notice_at !== null
            && $now->greaterThanOrEqualTo($request->erase_after) && $now->greaterThanOrEqualTo($request->last_notice_at->addDays(3));
    }
}
