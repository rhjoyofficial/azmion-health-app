<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;

/**
 * What a doctor reads first about a patient: age, sex, allergies, conditions (plan-WP-19 decision 7), for modules that may not use the
 * Accounts models. It asks nobody's right: the caller has asked for the consult and writes the access log.
 */
final readonly class PatientProfile
{
    public function __construct(private BirthDate $births) {}

    /** @return array{name: string, age: int|null, sex: string, bloodGroup: string|null, allergies: list<array{words: string, severity: string|null, reaction: string|null}>, conditions: list<array{words: string, since: string|null, status: string}>}|null null for somebody who is removed, erased or switched off */
    public function of(string $personId): ?array
    {
        $person = Person::query()->open()->whereKey($personId)->first();
        if ($person === null) {
            return null;
        }

        return [
            'name' => $person->display_name,
            'age' => $person->birth_date === null ? null : $this->births->age($person->birth_date),
            'sex' => $person->sex,
            'bloodGroup' => $person->blood_group,
            'allergies' => array_values(PersonAllergy::query()->where('person_id', $personId)->orderBy('created_at')->orderBy('id')->get()
                ->map(static fn (PersonAllergy $one): array => ['words' => $one->substance, 'severity' => $one->severity, 'reaction' => $one->reaction_enc])->all()),
            'conditions' => array_values(PersonCondition::query()->where('person_id', $personId)->orderBy('created_at')->orderBy('id')->get()
                ->map(static fn (PersonCondition $one): array => ['words' => $one->text_enc, 'since' => $one->onset_on?->format('Y-m-d'), 'status' => $one->status])->all()),
        ];
    }

    /** @return array{name: string|null, age: int|null}|null the first name and the age: all a doctor sees whom the patient has not said yes to */
    public function beforeTheYes(string $personId): ?array
    {
        $person = Person::query()->open()->whereKey($personId)->first(['id', 'display_name', 'birth_date']);

        return $person === null ? null : [
            'name' => PersonNames::first($person->display_name),
            'age' => $person->birth_date === null ? null : $this->births->age($person->birth_date),
        ];
    }
}
