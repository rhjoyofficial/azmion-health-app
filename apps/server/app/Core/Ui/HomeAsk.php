<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Models\User;

/** Who looks at the home page of a patient, and whose page it is at this moment (PA-15): the own person or the one who was picked. */
final readonly class HomeAsk
{
    /** @param  bool  $isAgain  the open page asks for some of its parts again: nobody has read anything new, so the access log gets no line */
    public function __construct(public User $viewer, public string $personId, public bool $isAgain = false) {}
}
