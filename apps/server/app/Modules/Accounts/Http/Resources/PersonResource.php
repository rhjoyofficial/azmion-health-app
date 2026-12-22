<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Resources;

use App\Core\Audit\AccessLogger;
use App\Models\User;
use App\Modules\Accounts\Actions\Profile\ComputeCompleteness;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\NidNumber;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;

/**
 * A person as one reader may see them (plan-WP-08 decision 48, RL-14): only the field groups PersonAccess lets this
 * viewer read are in the array, the others are absent, never null. Showing health fields of another person writes one
 * access log row on that person (decision 19). The whole NID is never here (decision 7).
 */
final class PersonResource
{
    public function __construct(
        private readonly PersonAccess $access,
        private readonly AccessLogger $accessLog,
        private readonly BirthDate $birthDate,
        private readonly ComputeCompleteness $completeness,
    ) {}

    /** @return array<string, mixed> the `PersonView` (own: `OwnProfile`) of types/accounts-pages.d.ts */
    public function forPage(User $viewer, Person $person): array
    {
        $manages = $this->access->basis($viewer, $person->id, Scope::Manage) !== null;
        $base = "/app/people/{$person->id}";
        $view = ['personId' => $person->id];
        foreach ($this->groups($viewer, $person) as $field => $value) {
            $view += match ($field) {
                'display_name' => ['name' => $value],
                'birth_date' => ['birthDate' => $value],
                'preferred_language' => ['preferredLanguage' => $value],
                'upazila_id' => ['upazilaId' => $value],
                'blood_group' => ['bloodGroup' => $value],
                'nid' => ['nidMasked' => $value],
                'completeness_pct' => ['completenessPct' => $value],
                'missing_fields' => ['missingFields' => $value],
                'allergies' => ['allergies' => array_map(fn (array $row): array => [
                    'id' => $row['id'], 'substance' => $row['substance'], 'genericName' => $row['generic_name'], 'reaction' => $row['reaction'],
                    'severity' => $row['severity'], 'source' => $row['source'], ...self::urls("{$base}/allergies/{$row['id']}", $manages && $row['source'] === 'patient'),
                ], $value)],
                'conditions' => ['conditions' => array_map(fn (array $row): array => [
                    'id' => $row['id'], 'condition' => $row['condition'], 'onsetDate' => $row['onset_date'], 'status' => $row['status'],
                    'source' => $row['source'], ...self::urls("{$base}/conditions/{$row['id']}", $manages && $row['source'] === 'patient'),
                ], $value)],
                default => [$field => $value],
            };
        }

        return $view;
    }

    /** @return array<string, mixed> the same field groups with the API's names (spec/05 `/me`, `/profiles/{id}`) */
    public function forApi(User $viewer, Person $person): array
    {
        $view = ['id' => $person->id];
        foreach ($this->groups($viewer, $person) as $field => $value) {
            $view[match ($field) {
                'display_name' => 'name',
                'nid' => 'nid_masked',
                default => $field,
            }] = $value;
        }

        return $view;
    }

    /** @return array<string, mixed> field group => value, only the readable ones */
    private function groups(User $viewer, Person $person): array
    {
        $fields = $this->access->readableFields($viewer, $person->id);
        $health = array_intersect(PersonAccess::FIELDS_HEALTH, $fields) !== [];
        $this->logHealthRead($viewer, $person, $health);
        $birth = CarbonImmutable::parse((string) $person->birth_date, 'UTC');
        $identity = in_array('nid', $fields, true) ? PersonIdentity::query()->where('person_id', $person->id)->first() : null;
        // Computed now, both of them: the stored percentage is as old as the last save, and `accounts.profile_required_fields`
        // may have changed since, so it could say 100 beside a missing field (review RW8A-SEC, W8A-8).
        $complete = $this->completeness->handle($person);

        $groups = [];
        foreach ($fields as $field) {
            $groups[$field] = match ($field) {
                'age' => $this->birthDate->age($birth),
                'birth_date' => $birth->format('Y-m-d'),
                'allergies' => $this->allergies($person),
                'conditions' => $this->conditions($person),
                'nid' => NidNumber::mask($identity?->nid_number_enc),
                'address' => $identity?->address_enc,
                'completeness_pct' => $complete['pct'],
                'missing_fields' => $complete['missing'],
                default => $person->getAttribute($field),
            };
        }

        return $groups;
    }

    /** @return list<array{id: string, substance: string, generic_name: string|null, reaction: string|null, severity: string, source: string}> */
    private function allergies(Person $person): array
    {
        return array_values($person->allergies()->orderBy('created_at')->orderBy('id')->get()->map(fn (PersonAllergy $row): array => [
            'id' => $row->id, 'substance' => $row->substance, 'generic_name' => $row->substance_generic, 'reaction' => $row->reaction_enc,
            'severity' => $row->severity ?? 'unknown', 'source' => $row->source,
        ])->all());
    }

    /** @return list<array{id: string, condition: string, onset_date: string|null, status: string, source: string}> */
    private function conditions(Person $person): array
    {
        return array_values($person->conditions()->with('recorder')->orderBy('created_at')->orderBy('id')->get()->map(fn (PersonCondition $row): array => [
            'id' => $row->id, 'condition' => $row->text_enc,
            'onset_date' => $row->onset_on === null ? null : CarbonImmutable::parse((string) $row->onset_on)->format('Y-m-d'),
            'status' => $row->status, 'source' => $row->isFromPatient() ? 'patient' : 'doctor',
        ])->all());
    }

    /** One access log row per answer that shows health fields of another person, with the basis that opened them. */
    private function logHealthRead(User $viewer, Person $person, bool $health): void
    {
        if (! $health) {
            return;
        }
        $basis = $this->access->basis($viewer, $person->id, Scope::Prescriptions) ?? $this->access->basis($viewer, $person->id, Scope::Consults);
        if ($basis !== null && $basis !== PersonBasis::Own) {
            $this->accessLog->log($person->id, $person, PersonAccess::accessBasis($basis));
        }
    }

    /** @return array{updateUrl: string|null, removeUrl: string|null} */
    private static function urls(string $url, bool $editable): array
    {
        return ['updateUrl' => $editable ? $url : null, 'removeUrl' => $editable ? $url : null];
    }
}
