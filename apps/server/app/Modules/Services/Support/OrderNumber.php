<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Illuminate\Support\Facades\DB;

/** SO-<Dhaka year>-<at least 6 digits>, from a sequence as for a booking: nobody waits for a number, and a gap says nothing. */
final class OrderNumber
{
    public function __construct(private readonly Clock $clock) {}

    public function next(): string
    {
        return sprintf('SO-%s-%06d', DhakaTime::toDhaka($this->clock->now())->format('Y'), (int) DB::scalar("SELECT nextval('service_order_number_seq')"));
    }
}
