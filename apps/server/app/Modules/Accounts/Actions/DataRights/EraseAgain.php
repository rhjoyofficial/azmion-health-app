<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Erasure\DeletionLocks;
use App\Modules\Accounts\Support\Erasure\ErasedRecord;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Foundation\Actions\TombstoneLogin;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The erasure of somebody who was erased already, after the database came back from a copy (plan-WP-25 decision 14). Everything was asked and
 * waited for the first time: the wait, the last notice, the stops. The log outside the database is the witness. So this asks for none of it
 * again and sends no text; the one question that stays is the legal hold.
 *
 * The request in the copy may be at any earlier step, or not be there yet. It ends as "done" when the copy holds the whole way to it, else as
 * "cancelled", with what was erased written in it: the database lets no request be done without its last notice, and none is invented here.
 */
final class EraseAgain implements ErasesAgain
{
    public function __construct(
        private readonly DeletionLocks $locks,
        private readonly LegalHolds $holds,
        private readonly ErasedRecord $record,
        private readonly TombstoneLogin $login,
        private readonly Clock $clock,
    ) {}

    public function eraseAgain(string $personId): bool
    {
        return $this->locks->transaction(function () use ($personId): bool {
            $request = $this->request($personId);
            $this->locks->take($request->id);
            $request->refresh();
            $person = Person::query()->findOrFail($personId);
            if ($person->erased_at !== null) {
                return true;
            }
            if ($this->holds->blocks($personId)) {
                return false;
            }

            $user = $person->user_id === null ? null : User::query()->findOrFail($person->user_id);
            $run = new ErasureRun(ErasureLog::TRIGGER, ErasureLog::RULE, $request->id, (string) Str::uuid7(), $user === null ? null : $person->id);
            $this->record->erase($request, $person, new ErasureContext($run, $person->id, $user?->id));
            if ($user !== null) {
                $this->login->handle($user, $run);
            }
            $now = $this->clock->now();
            $request->forceFill(['status' => $this->wentTheWholeWay($request, $now) ? 'done' : 'cancelled', 'closed_at' => $now])->save();

            return true;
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
