<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Plain facts of a person for later modules, which may not use the Accounts models (plan-WP-08 decision 3, Interfaces 20).
 * It asks nobody's right: each method gives the least its caller needs, tests/Architecture/RulesTest.php names the files
 * that may call it, and the caller of forDuty() writes the read into `access_logs` with its own basis. It answers also for
 * a switched-off person, where PersonAccess says null: a doctor with an open critical alert must be able to call.
 */
final class PersonFacts
{
    /** Null for an erased or unknown person. */
    public function forDuty(string $personId): ?DutyFacts
    {
        $person = $this->living($personId)?->first(['id', 'user_id', 'display_name', 'birth_date', 'sex']);
        if ($person === null) {
            return null;
        }
        $login = $person->user_id === null ? null : User::query()->find($person->user_id);
        $phone = $login?->phone_enc;

        return new DutyFacts(
            $person->display_name,
            self::date($person->birth_date),
            $person->sex,
            is_string($phone) && $phone !== '' ? $phone : null,
            $login?->id,
        );
    }

    /** For the page of a call, the order page of a partner (WP-22) and the pages of a health worker's open session (WP-24c). The caller asks before whether the viewer may know more than the name. Null for an erased or unknown person. */
    public function forCall(string $personId): ?ConsultPerson
    {
        $person = $this->living($personId)?->first(['id', 'display_name', 'birth_date', 'sex']);

        return $person === null ? null : new ConsultPerson($person->display_name, self::date($person->birth_date), $person->sex);
    }

    /**
     * The birth date alone, for the danger check of the Vault, which needs the age limit when a value is saved. It is used
     * inside the check and never shown or handed on, so it writes no access row. Null for an erased or unknown person.
     */
    public function birthDate(string $personId): ?CarbonImmutable
    {
        return self::date($this->living($personId)?->first(['id', 'birth_date'])?->birth_date);
    }

    /** @return Builder<Person>|null */
    private function living(string $personId): ?Builder
    {
        return Str::isUuid($personId) ? Person::query()->whereKey($personId)->whereNull('erased_at') : null;
    }

    private static function date(mixed $date): ?CarbonImmutable
    {
        return $date === null ? null : CarbonImmutable::parse($date);
    }
}
