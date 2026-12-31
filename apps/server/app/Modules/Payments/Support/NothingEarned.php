<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\ConsultFinal;

/** While no module of perks is there: a consult earns nothing. */
final class NothingEarned implements ConsultFinal
{
    public function credit(string $bookingId): void {}
}
