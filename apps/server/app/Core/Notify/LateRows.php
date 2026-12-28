<?php

declare(strict_types=1);

namespace App\Core\Notify;

use Illuminate\Support\Facades\DB;

/**
 * The net under every erasure (plan-WP-15 decision 9). A message, a notice or a planned reminder that somebody wrote for a login while it
 * was erased, and that was committed after the erasure, was seen by nobody. MessageDelivery deletes such a message when it comes to it;
 * this takes what is left, every night (`messages:end-old`).
 *
 * After an erasure no row names the login any more, so whatever names an erased one is late. "Your account is deleted" names none. A
 * login under a legal hold is never erased, so nothing that is held is here.
 *
 * A thousand at a time, each batch its own commit. Two runs at once do no harm: one leaves out what the other one holds, and for a
 * message it waits and then finds nothing.
 */
final class LateRows
{
    public const int BATCH = 1000;

    public const string LOGINS = "SELECT u.id FROM users u WHERE u.status = 'erased' AND u.id > ? AND EXISTS (SELECT 1 FROM message_logs m WHERE m.user_id = u.id) ORDER BY u.id LIMIT ?";

    public const string NOTICES = <<<'SQL'
        DELETE FROM notifications WHERE (id, created_at) IN (
            SELECT late.id, late.created_at FROM users u JOIN notifications late ON late.user_id = u.id
             WHERE u.status = 'erased' LIMIT ? FOR UPDATE OF late SKIP LOCKED)
        SQL;

    public const string PLANNED = <<<'SQL'
        DELETE FROM scheduled_notifications WHERE id IN (
            SELECT late.id FROM users u JOIN scheduled_notifications late ON late.user_id = u.id
             WHERE u.status = 'erased' LIMIT ? FOR UPDATE OF late SKIP LOCKED)
        SQL;

    public function __construct(private readonly EndMessagesOf $messages) {}

    /** @return array{message_logs: int, notifications: int, scheduled_notifications: int} how many rows it deleted or emptied */
    public function end(): array
    {
        return ['message_logs' => $this->endMessages(), 'notifications' => $this->delete(self::NOTICES), 'scheduled_notifications' => $this->delete(self::PLANNED)];
    }

    private function endMessages(): int
    {
        [$ended, $after] = [0, '00000000-0000-0000-0000-000000000000'];
        do {
            $logins = array_map(strval(...), array_column(DB::select(self::LOGINS, [$after, self::BATCH]), 'id'));
            foreach ($logins as $login) {
                $done = DB::transaction(fn (): array => $this->messages->erased(null, $login, null), 3);
                $ended += count($done['deleted']) + count($done['emptied']);
                $after = $login;
            }
        } while (count($logins) === self::BATCH);

        return $ended;
    }

    private function delete(string $sql): int
    {
        $ended = 0;
        do {
            $gone = DB::delete($sql, [self::BATCH]);
            $ended += $gone;
        } while ($gone === self::BATCH);

        return $ended;
    }
}
