<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\Casts\PgArray;
use App\Core\Notify\Models\MessageLog;
use App\Core\People\Contracts\HeldPeople;
use App\Core\Time\Clock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
 * - About somebody else who is under a legal hold: only what belongs to the erased login goes (login, sealed number, notice), and it does
 *   not leave any more. Person, thing, text and times stay until the hold ends, then `messages:end-old` takes the row by its age.
 */
final class EndMessagesOf
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  string|null  $personId  null for a login without a person: the applicant of a doctor's application
     * @param  string|null  $userId  the login; null for a dependant
     * @param  string|null  $phoneHash  the keyed hash of its number, raw bytes, read before the login is emptied
     * @return array{deleted: list<string>, emptied: list<string>, held: list<string>, kept: int} ids; `held`: only the login went out,
     *                                                                                            `kept`: how many other rows keep the hash of the number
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
        $aboutHeld = $this->aboutHeldPeople(array_values($rows->all()), $personId);

        $done = ['deleted' => [], 'emptied' => [], 'held' => [], 'kept' => 0];
        foreach ($rows as $row) {
            $isHeld = in_array($row->id, $aboutHeld, true);
            $isTheirs = $row->user_id === null || $row->user_id === $userId;
            $what = $this->end($row, $isTheirs, $isHeld);
            if ($what !== null) {
                $done[$what][] = $row->id;
            }
            $done['kept'] += $isTheirs && ! $isHeld && $what !== 'deleted' ? 1 : 0;
        }

        return $done;
    }

    /**
     * One row, locked by the caller, that is about to leave: was its login or its person erased meanwhile? An erasure takes both out of
     * every row it finds, so a row that still names one was written while they were erased. It gets what the erasure would have done.
     *
     * @return bool it may still leave: nobody was erased, or the erasure lets it go all the same
     */
    public function mayStillLeave(MessageLog $row): bool
    {
        if ($row->user_id === null && $row->person_id === null) {
            return true;
        }
        $erased = DB::selectOne("SELECT EXISTS (SELECT 1 FROM users WHERE id = ? AND status = 'erased') AS login, EXISTS (SELECT 1 FROM persons WHERE id = ? AND erased_at IS NOT NULL) AS person",
            [$row->user_id, $row->person_id]);
        $isLoginErased = (bool) data_get($erased, 'login');
        $isPersonErased = (bool) data_get($erased, 'person');
        if (! $isLoginErased && ! $isPersonErased) {
            return true;
        }

        $isTheirs = $row->user_id === null || $isLoginErased;
        $isHeld = $isTheirs && $this->aboutHeldPeople([$row], $isPersonErased ? $row->person_id : null) !== [];
        $leaves = ! $isHeld && $this->leavesAllTheSame($row, $isTheirs);
        $what = $this->end($row, $isTheirs, $isHeld);
        Log::info('message.late', ['message' => $row->id, 'done' => $what]);

        return $leaves;
    }

    /**
     * Of these rows those about somebody else who is under a legal hold: whoever deletes their own account may not take the messages of a
     * held patient along. An erased person is under none. When nobody answers for the holds, everybody else counts as held.
     *
     * @param  list<MessageLog>  $rows
     * @return list<string>
     */
    private function aboutHeldPeople(array $rows, ?string $personId): array
    {
        $asked = array_filter($rows, fn (MessageLog $row): bool => $row->person_id !== null && $row->person_id !== $personId);
        if ($asked === []) {
            return [];
        }
        $isHeld = app()->bound(HeldPeople::class) ? app(HeldPeople::class)->sql('m.person_id', 'm.user_id') : 'TRUE';
        $ids = array_values(array_map(fn (MessageLog $row): string => $row->id, $asked));

        return array_map(strval(...), array_column(DB::select(<<<SQL
            SELECT m.id FROM message_logs m JOIN persons p ON p.id = m.person_id
             WHERE m.id = ANY (?::uuid[]) AND p.erased_at IS NULL AND {$isHeld}
            SQL, [PgArray::literal($ids)]), 'id'));
    }

    /** @return 'deleted'|'emptied'|'held'|null null: there was nothing to do */
    private function end(MessageLog $row, bool $isTheirs, bool $isHeld): ?string
    {
        if ($isTheirs && $row->to_hash === null && ! $isHeld) {
            MessageLog::query()->exactly($row->id, $row->createdAtText())->delete();

            return 'deleted';
        }
        $waits = in_array($row->status, [MessageState::Queued->value, MessageState::Waiting->value], true);
        $leaves = ! $isHeld && $this->leavesAllTheSame($row, $isTheirs);
        $this->forget($row, $isTheirs, $isHeld);
        if (! $leaves) {
            $row->body_enc = $isHeld ? $row->body_enc : null;
            $row->to_enc = null;
            if ($waits) {
                $row->status = MessageState::Skipped->value;
                $row->reason = $row->again_after_unknown > 0 ? 'after_unknown_erased' : 'erased';
                $row->due_at = null;
            } elseif ($row->status === MessageState::Unknown->value) {
                $row->due_at = null;
            }
        }
        if (! $row->isDirty()) {
            return null;
        }
        $row->updated_at = $this->clock->now();
        $row->saveExactly();

        return $isHeld ? 'held' : 'emptied';
    }

    private function leavesAllTheSame(MessageLog $row, bool $isTheirs): bool
    {
        return NoticeRules::goesInAnyCase($row->template_key)
            && in_array($row->status, [MessageState::Queued->value, MessageState::Waiting->value, MessageState::Sending->value], true)
            // The number of an erased login is gone; only a row that carries its own can still be sent. And who may hear about
            // an erased person cannot be asked any more, so a parent gets only what asks for no circle about the child.
            && ($isTheirs ? $row->circle === Circle::Number->value : Circle::from($row->circle)->asksNobody());
    }

    private function forget(MessageLog $row, bool $isTheirs, bool $isHeld): void
    {
        if (! $isHeld) {
            $row->person_id = null;
            $row->about_type = null;
            $row->about_id = null;
        }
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
