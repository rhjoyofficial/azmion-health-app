<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\DataRights\AgainOutcome;
use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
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
 * again and sends no text. Two questions stay: the legal hold, and what of theirs is open in the copy, like an order that runs. Then they wait as
 * before the erasure: switched off, seen by nobody, until the ordinary run erases them. A copy older than their acceptance has nobody who said yes and
 * no day; the admin who opens the app says yes then, and the wait begins anew, because the database gives nobody less than fourteen days.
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

    public function eraseAgain(string $recordId, ErasureRun $run, ?User $confirmedBy): AgainOutcome
    {
        return $this->locks->transaction(function () use ($recordId, $run, $confirmedBy): AgainOutcome {
            $personId = $recordId;
            $request = $this->request($personId);
            $this->locks->take($request->id);
            $request->refresh();
            $person = Person::query()->findOrFail($personId);
            if ($person->erased_at !== null) {
                return AgainOutcome::buried();
            }
            if ($this->holds->blocks($personId)) {
                return AgainOutcome::held();
            }
            $open = $this->checks->openThingsOf($person);
            if ($open !== []) {
                if ($request->status !== 'switched_off' && $confirmedBy !== null) {
                    $this->accept->again($confirmedBy, $person, $request);
                }

                return AgainOutcome::waiting(implode(', ', $open));
            }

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

    private function request(string $personId): DataRightsRequest
    {
        $open = DataRightsRequest::query()->where('person_id', $personId)->where('type', 'deletion')->whereNotIn('status', ['done', 'refused', 'cancelled'])->first();

        return $open ?? DataRightsRequest::query()->create([
            'person_id' => $personId, 'requested_by' => Person::query()->findOrFail($personId)->user_id ?? SystemActor::ID, 'type' => 'deletion', 'status' => 'received', 'due_at' => $this->clock->now(),
        ]);
    }

    private function wentTheWholeWay(DataRightsRequest $request, CarbonImmutable $now): bool
    {
        return $request->status === 'switched_off' && $request->stopped_at === null && $request->erase_after !== null && $request->last_notice_at !== null
            && $now->greaterThanOrEqualTo($request->erase_after) && $now->greaterThanOrEqualTo($request->last_notice_at->addDays(3));
    }
}
