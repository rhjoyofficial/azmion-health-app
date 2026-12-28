<?php

declare(strict_types=1);

namespace App\Core\Notify;

use Illuminate\Support\Facades\DB;

/**
 * The net under every erasure (plan-WP-15 decision 9). A message, a notice or a planned reminder that somebody wrote for a login, or about
 * a child, while they were erased, was seen by no erasure. MessageDelivery ends such a message when it comes to it; this takes what is
 * left, every night (`messages:end-old`).
 *
 * After an erasure no row names the login or the person any more, so whatever names an erased one is late. "Your account is deleted" names
 * nobody. A message goes by the rule of EndMessagesOf, also about somebody else who is under a legal hold. Notices and planned reminders
 * go, as in every erasure (SecuritySection): they are the copy in the notice centre of a login that is gone, and what they tell stands on
 * facts that a hold keeps elsewhere.
 *
 * A thousand at a time, each batch its own commit. Two runs at once do no harm: one leaves out what the other one holds, and for a
 * message it waits and then finds nothing.
 */
final class LateRows
{
    private const int BATCH = 1000;

    private const string FIRST = '00000000-0000-0000-0000-000000000000';

    /** The one who was erased, by the column that names them. */
    private const array ERASED = [
        'user_id' => "users gone ON gone.id = late.user_id AND gone.status = 'erased'",
        'person_id' => 'persons gone ON gone.id = late.person_id AND gone.erased_at IS NOT NULL',
    ];

    public function __construct(private readonly EndMessagesOf $messages) {}

    /** @return array{message_logs: int, notifications: int, scheduled_notifications: int} how many rows it deleted or emptied */
    public function end(): array
    {
        return [
            // The login first: a row to an erased login goes whole, whomever it is about.
            'message_logs' => $this->endMessages('user_id') + $this->endMessages('person_id'),
            'notifications' => $this->delete('notifications', ['id', 'created_at'], 'user_id') + $this->delete('notifications', ['id', 'created_at'], 'person_id'),
            'scheduled_notifications' => $this->delete('scheduled_notifications', ['id'], 'user_id') + $this->delete('scheduled_notifications', ['id'], 'person_id'),
        ];
    }

    /** @param  'user_id'|'person_id'  $column */
    private function endMessages(string $column): int
    {
        [$ended, $after, $erased] = [0, self::FIRST, self::ERASED[$column]];
        do {
            $ids = array_map(strval(...), array_column(DB::select(
                "SELECT DISTINCT late.{$column} AS id FROM message_logs late JOIN {$erased} WHERE late.{$column} > ? ORDER BY 1 LIMIT ?", [$after, self::BATCH]), 'id'));
            foreach ($ids as $id) {
                $done = DB::transaction(fn (): array => $column === 'user_id' ? $this->messages->erased(null, $id, null) : $this->messages->erased($id, null, null), 3);
                $ended += count($done['deleted']) + count($done['emptied']) + count($done['held']);
                $after = $id;
            }
        } while (count($ids) === self::BATCH);

        return $ended;
    }

    /**
     * @param  'notifications'|'scheduled_notifications'  $table
     * @param  non-empty-list<string>  $key
     * @param  'user_id'|'person_id'  $column
     */
    private function delete(string $table, array $key, string $column): int
    {
        $erased = self::ERASED[$column];
        $sql = "DELETE FROM {$table} WHERE (".implode(', ', $key).') IN (SELECT late.'.implode(', late.', $key)
            ." FROM {$table} late JOIN {$erased} LIMIT ? FOR UPDATE OF late SKIP LOCKED)";
        $ended = 0;
        do {
            $gone = DB::delete($sql, [self::BATCH]);
            $ended += $gone;
        } while ($gone === self::BATCH);

        return $ended;
    }
}
