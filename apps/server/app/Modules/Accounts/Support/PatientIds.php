<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Which ids are patients: for a list of the office that must not lead to one, and that shows nobody their own side (plan-WP-24 decision 18). */
final class PatientIds
{
    public function __construct(private readonly PersonAccess $access, private readonly PersonsNear $near) {}

    /**
     * The people this human stands by (PersonAccess::standsBy), and their own logins as a patient. One human may have a login of the office
     * and one of a patient, so every login with the same phone number counts.
     *
     * @return array{persons: list<string>, logins: list<string>}
     */
    public function sideOf(User $reader): array
    {
        $logins = User::query()->whereKey($reader->id)
            ->orWhere(static fn ($query) => $query->whereNotNull('phone_hash')->whereRaw('phone_hash = (SELECT me.phone_hash FROM users me WHERE me.id = ?)', [$reader->id]))
            ->orderBy('id')->get();
        // Too many and never too few; standsBy() decides.
        $maybe = $this->near->of($reader);
        if ($maybe === []) {
            return ['persons' => [], 'logins' => self::patients($logins->modelKeys())];
        }
        // Read now, not what this request has read before: a link may have been made since.
        $this->access->forget();
        $this->access->readAhead(array_values(collect($maybe)->crossJoin($logins->modelKeys())->map(static fn (array $pair): array => [(string) $pair[1], (string) $pair[0]])->all()));
        $persons = array_values(array_filter($maybe, fn (string $id): bool => $logins->contains(fn (User $login): bool => $this->access->standsBy($login, $id))));

        return ['persons' => $persons, 'logins' => self::patients($logins->modelKeys())];
    }

    /**
     * @param  list<string>  $ids  any uuids, in small letters
     * @return array<string, true> those that are a person or the login of a patient
     */
    public function among(array $ids): array
    {
        $found = $ids === [] ? [] : [...DB::table('persons')->whereIn('id', $ids)->pluck('id')->all(), ...self::patients($ids)];

        return array_fill_keys(array_map(strval(...), $found), true);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, true> those that are a login of the office, of a doctor or of a partner
     */
    public function office(array $ids): array
    {
        return $ids === [] ? [] : array_fill_keys(array_map(strval(...), DB::table('users')->whereIn('id', $ids)->where('account_kind', '<>', 'patient')->pluck('id')->all()), true);
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<string>
     */
    private static function patients(array $ids): array
    {
        return array_values(array_map(strval(...), DB::table('users')->whereIn('id', $ids)->where('account_kind', 'patient')->pluck('id')->all()));
    }
}
