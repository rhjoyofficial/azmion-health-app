<?php

declare(strict_types=1);

namespace App\Core\Notify\Contracts;

use App\Core\Notify\Models\MessageLog;

/**
 * What happens when a message that must arrive did not (plan-WP-15 decision 7). A module answers for the things its senders name in
 * `about`: AskAgain knows whether the message may still go, FollowUps knows who hears that it never did.
 */
interface NotArrived
{
    /** While the row is locked, so a task may not be opened here (CallsInstead). Inside the transaction that marks the row as followed up, once for each thing and text, also when it went to several people. */
    public function follow(MessageLog $row): void;
}
