<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Models\User;
use App\Modules\Booking\Http\Middleware\InOpenSession;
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
        // The open session of the address must be with this patient; MayEnter asks for itself.
        $help = $doors === CallDoors::Helper ? InOpenSession::help($request) : null;
        if ($help !== null && $help->personId() !== $consult->person_id) {
            throw new NotFoundHttpException;
        }
        $role = app(MayEnter::class)->assert($user, $consult);
        $fits = match ($doors) {
            CallDoors::Doctor => $role === CallRole::Doctor,
            CallDoors::Side => ! in_array($role, [CallRole::Doctor, CallRole::HealthWorker], true) && ! $role->isGuest(),
            CallDoors::Helper => $role === CallRole::HealthWorker,
            CallDoors::Guest => $role->isGuest(),
        };

        return $fits ? new self($user, $consult, $role, $doors, $help?->assist->sessionId) : throw new NotFoundHttpException;
    }
}
