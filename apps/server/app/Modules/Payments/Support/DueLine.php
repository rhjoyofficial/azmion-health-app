<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\PatientDue;

/** An open due inside a basket: whose it is, for which booking, and what is still owed. */
final readonly class DueLine
{
    public function __construct(public string $dueId, public string $ownerId, public string $bookingId, public int $taka) {}

    public static function of(PatientDue $due): self
    {
        return new self($due->id, $due->payer_user_id, $due->booking_id, $due->owed_taka);
    }
}
