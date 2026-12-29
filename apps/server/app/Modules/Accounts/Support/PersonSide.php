<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use Illuminate\Support\Str;

/**
 * Everybody who stands on this person's side for one thing (plan-WP-12 decision 49): the person's own login, the managers of
 * the family, and the caregivers whose link carries the scope. Asked at the moment a notice is sent, never kept: a caregiver
 * whose access has ended, or a parent whose child has an own account now, is not in it any more.
 *
 * Every name found is asked again through PersonAccess::basis(), so an account that is closed, or a person who is switched off,
 * gives nobody. Shared is a no: whoever was shown some papers of a grown child gets no news of the child's bookings.
 */
final class PersonSide
{
    private const array SIDE = [PersonBasis::Own, PersonBasis::FamilyManager, PersonBasis::Caregiver];

    public function __construct(private readonly PersonAccess $access, private readonly Families $families) {}

    /** @return list<string> user ids, the person's own login or the managers first */
    public function userIds(string $personId, Scope $scope): array
    {
        if (! Str::isUuid($personId)) {
            return [];
        }
        $caregivers = User::query()->whereIn('id', CaregiverLink::query()->select('caregiver_user_id')->where('person_id', $personId)->where('status', 'active'))
            ->orderBy('id')->get()->all();
        // What this request read before may be older than the change the notice is about.
        $this->access->forget();

        $ids = [];
        foreach ([...$this->families->managersOfId($personId), ...$caregivers] as $user) {
            if (in_array($this->access->basis($user, $personId, $scope), self::SIDE, true)) {
                $ids[$user->id] = true;
            }
        }

        return array_map(strval(...), array_keys($ids));
    }
}
