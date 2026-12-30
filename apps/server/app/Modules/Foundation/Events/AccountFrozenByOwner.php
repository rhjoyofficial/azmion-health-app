<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** The owner of a login has frozen it by the link of a phone move ("this was not me"). Told inside the transaction of the freeze. */
final readonly class AccountFrozenByOwner
{
    use Dispatchable;

    public function __construct(public string $userId) {}
}
