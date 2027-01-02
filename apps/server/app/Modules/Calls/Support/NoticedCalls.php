<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SeenPeople;
use Illuminate\Support\Facades\DB;

/**
 * Which consults a notice of a call or of a recording may still lead this login to (plan-WP-15 decision 16): those of a person whose
 * consults, or whose recordings, it has today, never by a share, and not one that was hidden from it. Whether the room or the window is
 * still open is the question of the page.
 */
final class NoticedCalls
{
    public function __construct(private readonly PersonGuard $guard, private readonly SeenPeople $people) {}

    /**
     * @param  array<string, string|null>  $consults  id of the consult => the person the notice names
     * @param  Scope  $scope  Consults for the room, Recordings for a recording
     * @return list<string> the consults it may still open
     */
    public function of(User $reader, array $consults, Scope $scope): array
    {
        $people = $reader->account_kind !== 'patient' ? [] : array_values(array_filter(array_unique(array_filter($consults)),
            fn (string $personId): bool => ! in_array($this->guard->basisOf($reader, $personId, $scope), [null, PersonBasis::Shared], true)));
        if ($people === []) {
            return [];
        }
        $of = DB::table('consults')->whereIn('id', array_keys($consults))->whereIn('person_id', $people)
            ->whereNotIn('id', $this->people->hiddenIds($reader, $people, HiddenItemType::Consult))->pluck('person_id', 'id')->all();

        // The person the notice names, and no other.
        return array_values(array_filter(array_keys($of), static fn (string $id): bool => $of[$id] === $consults[$id]));
    }
}
