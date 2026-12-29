<?php

declare(strict_types=1);

namespace App\Core\Notify\Contracts;

use App\Core\Notify\Models\MessageLog;

/**
 * The other answer to a message that must arrive and did not (plan-WP-15 decision 7): somebody of ours calls. FollowUps asks it for
 * every row of the thing, and only when no other message about it may still arrive.
 */
interface CallsInstead
{
    /**
     * In the transaction that marks the row afterwards, before any row of the messages is locked: tasks come before messages in the
     * order of the locks. It may be asked again for the same news, so what it writes is written once.
     */
    public function call(MessageLog $row): void;
}
