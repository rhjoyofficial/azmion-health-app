<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/** A doctor at the desk of the alerts now: on duty, or supervising. Without a shift: a supervisor between two shifts. */
final readonly class DeskSeat
{
    public function __construct(public string $doctorId, public ?string $shiftId, public bool $isSupervisor) {}
}
