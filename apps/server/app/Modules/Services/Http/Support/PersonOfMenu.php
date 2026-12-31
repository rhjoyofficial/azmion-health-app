<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Support;

use App\Core\Auth\Contracts\PickedPerson;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Services\Support\OrderAccess;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Whom an address without a person means: the one picked on the home page, when this login may order for them, else the login itself.
 * It opens nothing; the page it leads to asks for the access itself.
 */
final readonly class PersonOfMenu
{
    public function __construct(private PickedPerson $picked, private OrderAccess $access, private ConsentStatus $own) {}

    public function idFor(Request $request, User $viewer): string
    {
        $picked = $this->picked->for($request)['personId'] ?? null;
        if ($picked !== null) {
            try {
                $this->access->side($viewer, $picked);

                return $picked;
            } catch (NotFoundHttpException) {
                // Not (any more) somebody this login orders for.
            }
        }

        return $this->own->personId($viewer) ?? throw new NotFoundHttpException;
    }
}
