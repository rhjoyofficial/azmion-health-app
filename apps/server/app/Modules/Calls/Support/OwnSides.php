<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Calls\Contracts\OwnConsults;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Support\NotSelfRule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which consults are somebody's own: as the doctor, on the patient's side (PersonAccess::standsBy), or as one who was in the room. One
 * human may have a login of the office and one of a patient, so every login with the same phone number counts, as with money.
 */
final class OwnSides implements OwnConsults
{
    public function __construct(private readonly PersonAccess $access, private readonly NotSelfRule $notSelf) {}

    public function isOwn(User $user, string $consultId): bool
    {
        return $this->among($user, [$consultId]) !== [];
    }

    public function among(User $user, array $consultIds): array
    {
        $consults = Consult::query()->whereKey($consultIds)->get(['id', 'doctor_id', 'person_id']);
        if ($consults->isEmpty()) {
            return [];
        }
        $logins = $this->loginsOf($user);
        $wasThere = DB::table('call_participants as p')->join('call_sessions as s', 's.id', '=', 'p.call_session_id')
            ->whereIn('s.consult_id', $consults->modelKeys())->whereIn('p.user_id', $logins->modelKeys())->distinct()->pluck('s.consult_id')->all();
        $doctors = $consults->pluck('doctor_id')->filter()->unique()->filter(fn (string $id): bool => $logins->contains(fn (User $login): bool => $this->notSelf->isSelf($login, $id)))->all();
        // Read now, not what this request has read before: a link may have been made since.
        $this->access->forget();
        $persons = $consults->pluck('person_id')->unique();
        $this->access->readAhead(array_values($persons->crossJoin($logins->modelKeys())->map(static fn (array $pair): array => [(string) $pair[1], (string) $pair[0]])->all()));
        $theirs = $persons->filter(fn (string $id): bool => $logins->contains(fn (User $login): bool => $this->access->standsBy($login, $id)))->all();

        return array_values($consults->filter(static fn (Consult $one): bool => in_array($one->id, $wasThere, true)
            || in_array($one->doctor_id, $doctors, true) || in_array($one->person_id, $theirs, true))->map(static fn (Consult $one): string => $one->id)->all());
    }

    /** @return Collection<int, User> */
    private function loginsOf(User $user): Collection
    {
        return User::query()->whereKey($user->id)
            ->orWhere(static fn ($query) => $query->whereNotNull('phone_hash')->whereRaw('phone_hash = (SELECT me.phone_hash FROM users me WHERE me.id = ?)', [$user->id]))
            ->orderBy('id')->get();
    }
}
