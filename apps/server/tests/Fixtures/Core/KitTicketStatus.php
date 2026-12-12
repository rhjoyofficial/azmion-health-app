<?php

declare(strict_types=1);

namespace Tests\Fixtures\Core;

enum KitTicketStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';
}
