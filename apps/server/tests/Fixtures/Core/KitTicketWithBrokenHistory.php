<?php

declare(strict_types=1);

namespace Tests\Fixtures\Core;

/** Same rows as KitTicket, but its history table does not exist: the history insert fails. */
final class KitTicketWithBrokenHistory extends KitTicket
{
    public function statusHistoryTable(): string
    {
        return 'kit_table_that_does_not_exist';
    }
}
