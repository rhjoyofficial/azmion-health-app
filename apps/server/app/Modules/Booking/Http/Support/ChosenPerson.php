<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Auth\Contracts\PickedPerson;
use App\Models\User;
use App\Modules\Booking\Support\BookingAccess;
use Illuminate\Http\Request;

/**
 * Whom an address without a person means: the one picked on the home page, when this viewer may book for them, else the viewer. It
 * opens nothing; the page it leads to asks for the access itself.
 */
final readonly class ChosenPerson
{
    public function __construct(private PickedPerson $picked, private BookingAccess $access) {}

    /** A login without a person of its own gets the 404 of BookingAccess::ownPersonId(). */
    public function idFor(Request $request, User $viewer): string
    {
        $picked = $this->picked->for($request)['personId'] ?? null;

        return $picked !== null && $this->access->isSide($viewer, $picked) ? $picked : $this->access->ownPersonId($viewer);
    }
}
