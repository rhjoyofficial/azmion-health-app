<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Models\User;
use App\Modules\Booking\Support\HelpSessions;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The consult of the address, for whoever may come into it. A consult of another person than the one in the address, one this login may
 * not enter, one behind the wrong door and one that does not exist are the same 404.
 */
final readonly class CallRequest
{
    private function __construct(public User $user, public Consult $consult, public CallRole $role, public CallDoors $doors, public ?string $helpId = null) {}

    public static function of(Request $request): self
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new NotFoundHttpException;
        }
        $doors = match (true) {
            $request->routeIs('console.*') => CallDoors::Doctor,
            $request->routeIs('hw.*') => CallDoors::Helper,
            $request->route('person') !== null => CallDoors::Side,
            default => CallDoors::Guest,
        };
        $consult = Consult::query()->find(strtolower((string) $request->route('consult'))) ?? throw new NotFoundHttpException;
        if ($doors === CallDoors::Side && $consult->person_id !== strtolower((string) $request->route('person'))) {
            throw new NotFoundHttpException;
        }
        // The session of the address, open and the worker's own, with this patient; MayEnter asks for itself.
        $helpId = $doors === CallDoors::Helper ? strtolower((string) $request->route('session')) : null;
        if ($helpId !== null && app(HelpSessions::class)->open($user, $helpId)->personId() !== $consult->person_id) {
            throw new NotFoundHttpException;
        }
        $role = app(MayEnter::class)->assert($user, $consult);
        $fits = match ($doors) {
            CallDoors::Doctor => $role === CallRole::Doctor,
            CallDoors::Side => ! in_array($role, [CallRole::Doctor, CallRole::HealthWorker], true) && ! $role->isGuest(),
            CallDoors::Helper => $role === CallRole::HealthWorker,
            CallDoors::Guest => $role->isGuest(),
        };

        return $fits ? new self($user, $consult, $role, $doors, $helpId) : throw new NotFoundHttpException;
    }
}
