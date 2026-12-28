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

    /** So many people ofMany() works through before it forgets what it read. */
    private const int AT_ONCE = 500;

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

    /**
     * userIds() for many people at once, for the reminders of one minute (plan-WP-15): the same answer in the same order, in six
     * statements for each 500 people. basis() decides about every name here too; it only finds the facts read ahead. No fact
     * lives from one batch to the next, nor after the last.
     *
     * @param  list<string>  $personIds
     * @return array<string, list<string>> user ids by person id, a person nobody stands beside with an empty list
     */
    public function ofMany(array $personIds, Scope $scope): array
    {
        $sides = array_fill_keys($personIds, []);
        foreach (array_chunk(array_values(array_filter(array_keys($sides), Str::isUuid(...))), self::AT_ONCE) as $some) {
            $links = CaregiverLink::query()->whereIn('person_id', $some)->where('status', 'active')->toBase()->get(['person_id', 'caregiver_user_id']);
            $logins = User::query()->whereIn('id', $links->pluck('caregiver_user_id')->unique()->values())->orderBy('id')->get();
            $byLogin = $links->groupBy('caregiver_user_id');
            $caregivers = [];
            foreach ($logins as $login) {
                foreach ($byLogin[$login->id] as $link) {
                    $caregivers[$link->person_id][] = $login;
                }
            }
            $managers = $this->families->managersOfIds($some);

            $this->access->forget();
            $asked = [];
            foreach ($some as $personId) {
                foreach ([...$managers[$personId], ...$caregivers[strtolower($personId)] ?? []] as $user) {
                    $asked[] = [$user, $personId];
                }
            }
            $this->access->readAhead(array_map(fn (array $pair): array => [$pair[0]->id, $pair[1]], $asked));
            foreach ($asked as [$user, $personId]) {
                if (in_array($this->access->basis($user, $personId, $scope), self::SIDE, true) && ! in_array($user->id, $sides[$personId], true)) {
                    $sides[$personId][] = $user->id;
                }
            }
            $this->access->forget();
        }

        return $sides;
    }
}
