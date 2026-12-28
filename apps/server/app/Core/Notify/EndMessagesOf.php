<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;
use App\Core\Time\Clock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What becomes of the messages of somebody who is erased (plan-WP-15 decisions 9 and 18), inside the transaction of the
 * erasure. Three kinds of rows lead to a person: by their login, by their number, and by `person_id`: that is also a
 * message to a parent about a child, and there the parent stays.
 *
 * - Waiting to leave: ends as `skipped`, reason `erased`. The words a person must get in any case (NoticeRules) leave
 *   all the same when they carry their own number, such as "Your account is deleted"; their text and number go when they end.
 * - A worker is just asking the service (`sending`): number and text are in its hands, so this one try goes on and its
 *   answer is written. The row is emptied now, so there is no second try: MessageDelivery ends it, also after "later".
 * - Nobody knows whether it went out (`unknown`): stays so, emptied; no second try, and nobody is asked to call.
 * - Every other row is emptied: the login, the person, what it was about and the text. The keyed hash of the number and its
 *   masked form stay until `retention.message_logs.days`. A row without a number is deleted.
 */
final class EndMessagesOf
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  string|null  $personId  null for a login without a person: the applicant of a doctor's application
     * @param  string|null  $userId  the login; null for a dependant
     * @param  string|null  $phoneHash  the keyed hash of its number, raw bytes, read before the login is emptied
     * @return array{deleted: list<string>, emptied: list<string>, kept: int} ids, and how many rows keep the hash of the number
     */
    public function erased(?string $personId, ?string $userId, ?string $phoneHash): array
    {
        if ($personId === null && $userId === null) {
            throw new LogicException('an erasure names a person or a login');
        }
        // A number that another login has too (patient and doctor) still leads to that one: then only the rows that name this login go.
        if ($phoneHash !== null && DB::table('users')->where('phone_hash', Bytea::literal($phoneHash))->where('id', '!=', $userId)->exists()) {
            $phoneHash = null;
        }
        // Held one after the other by id, as every other writer does, and read as they are after the wait.
        $rows = MessageLog::query()
            ->where(fn (Builder $any) => $any->when($personId !== null, fn (Builder $or) => $or->orWhere('person_id', $personId))
                ->when($userId !== null, fn (Builder $or) => $or->orWhere('user_id', $userId))
                // A number may have belonged to another login before: a row that names one is theirs.
                ->when($phoneHash !== null, fn (Builder $or) => $or->orWhere(fn (Builder $number) => $number
                    ->where('to_hash', Bytea::literal((string) $phoneHash))->whereNull('user_id'))))
            ->orderBy('id')->lockForUpdate()->get();

        $done = ['deleted' => [], 'emptied' => [], 'kept' => 0];
        foreach ($rows as $row) {
            $isTheirs = $row->user_id === null || $row->user_id === $userId;
            $waits = in_array($row->status, [MessageState::Queued->value, MessageState::Waiting->value], true);

            if ($isTheirs && $row->to_hash === null) {
                MessageLog::query()->exactly($row->id, $row->createdAtText())->delete();
                $done['deleted'][] = $row->id;

                continue;
            }
            $leaves = $this->leavesAllTheSame($row, $isTheirs);
            $this->forget($row, $isTheirs);
            if (! $leaves) {
                $row->body_enc = null;
                $row->to_enc = null;
                if ($waits) {
                    $row->status = MessageState::Skipped->value;
                    $row->reason = $row->again_after_unknown > 0 ? 'after_unknown_erased' : 'erased';
                    $row->due_at = null;
                } elseif ($row->status === MessageState::Unknown->value) {
                    $row->due_at = null;
                }
            }

            if ($row->isDirty()) {
                $row->updated_at = $this->clock->now();
                $row->saveExactly();
                $done['emptied'][] = $row->id;
            }
            $done['kept'] += $isTheirs ? 1 : 0;
        }

        return $done;
    }

    private function leavesAllTheSame(MessageLog $row, bool $isTheirs): bool
    {
        return NoticeRules::goesInAnyCase($row->template_key)
            && in_array($row->status, [MessageState::Queued->value, MessageState::Waiting->value, MessageState::Sending->value], true)
            // The number of an erased login is gone; only a row that carries its own can still be sent. And who may hear about
            // an erased person cannot be asked any more, so a parent gets only what asks for no circle about the child.
            && ($isTheirs ? $row->circle === Circle::Number->value : Circle::from($row->circle)->asksNobody());
    }

    private function forget(MessageLog $row, bool $isTheirs): void
    {
        $row->person_id = null;
        $row->about_type = null;
        $row->about_id = null;
        // `notice_keys` still knows that it was told.
        $row->once_key = null;
        if ($isTheirs) {
            $row->user_id = null;
            $row->notification_id = null;
            $row->notification_at = null;
        }
        // Nobody is asked to call an erased person, or about one.
        if ($row->must_arrive && $row->followed_up_at === null) {
            $row->followed_up_at = $this->clock->now();
        }
    }
}
