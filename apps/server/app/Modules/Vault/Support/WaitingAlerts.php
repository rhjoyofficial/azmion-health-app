<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use Carbon\CarbonImmutable;

/** The open alerts before one seat, in numbers alone: how many, how many of them nobody has taken yet, and when the newest of those came. */
final readonly class WaitingAlerts
{
    public function __construct(public int $open, public int $untaken, public ?CarbonImmutable $newestAt, public DeskSeat $seat) {}
}
