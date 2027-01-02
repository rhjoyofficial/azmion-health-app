<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Core\Database\InTransaction;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Actions\Family\AddDependant;
use App\Modules\Accounts\Actions\Profile\ComputeCompleteness;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\BirthDateTries;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\RelationshipAges;
use App\Modules\Accounts\Support\SwitchedOff;
use Carbon\CarbonImmutable;

/**
 * Operations fix profile fields of a correction request (plan-WP-08 decision 32). Runs inside the transaction of
 * TransitionDataRequest, which has checked who asks and holds the locks of the person and, for a birth date, of their families.
 *
 * It writes the person the way UpdateProfile does (the same version check, birth date rules, completeness and audit
 * row), not through it: UpdateProfile asks PersonAccess which fields the actor may edit, and staff have no basis on a
 * patient there. The audit row names the request (`data request {id}`), so the patient's own trail says why.
 */
final class ApplyCorrection
{
    /** The fields operations may fix; the area stays the patient's own (types/admin-pages.d.ts), health rows a doctor's. */
    public const array FIELDS = ['display_name', 'birth_date', 'sex', 'preferred_language', 'blood_group'];

    public function __construct(
        private readonly BirthDate $birthDate,
        private readonly ComputeCompleteness $completeness,
        private readonly ConsentRows $consent,
        private readonly AuditLogger $audit,
        private readonly SwitchedOff $switchedOff,
        private readonly RelationshipAges $ages,
        private readonly BirthDateTries $tries,
    ) {}

    /**
     * @param  array<string, string|null>  $fields  column => value, checked by the Form Request; birth_date is Y-m-d
     * @param  string|null  $version  the version of the person the form was opened with
     * @return list<string> the fields it changed, by name
     */
    public function handle(User $staff, DataRightsRequest $request, array $fields, ?string $version): array
    {
        InTransaction::assert('a correction is applied inside the transaction that moves its request');
        if ($request->type !== 'correction' || array_diff(array_keys($fields), self::FIELDS) !== []) {
            throw new AccountsProblem('field_not_allowed');
        }

        if ($this->switchedOff->isOff($request->person_id)) {
            throw new AccountsProblem('request_switched_off', 409);
        }
        ETag::check('persons', $request->person_id, $version);
        $person = Person::query()->findOrFail($request->person_id);
        if ($person->erased_at !== null) {
            throw new AccountsProblem('field_not_allowed');
        }
        $changed = array_filter($fields, fn (?string $value, string $field): bool => $value !== self::now($person, $field), ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return [];
        }
        $names = array_keys($changed);
        sort($names);
        if (array_key_exists('birth_date', $changed)) {
            if ($changed['birth_date'] === null) {
                throw new AccountsProblem('birth_date_impossible', 422, 'birth_date');
            }
            $this->tries->count($staff->id, $person->id, $changed['birth_date']);
            $birth = CarbonImmutable::parse($changed['birth_date'], 'UTC');
            $this->birthDate->assertPossible($birth);
            $this->ages->assertStillFits($person, $birth, null);
            if ($person->user_id !== null) {
                $this->birthDate->assertOwnAccountAge($birth);
            } elseif ($this->birthDate->hasOwnAccountAge($birth) && ! $this->consent->isGiven($person->id, AddDependant::DECLARATION)) {
                // Only the family manager can say that an adult agreed (decision 13), so they make this change themselves.
                throw new AccountsProblem('correction_needs_declaration', 422, 'birth_date');
            }
        }

        $before = array_map(fn (string $field): ?string => self::now($person, $field), array_combine(array_keys($changed), array_keys($changed)));
        $person->forceFill($changed);
        $pct = $this->completeness->handle($person)['pct'];
        if ($pct !== $person->completeness_pct) {
            $before['completeness_pct'] = $person->completeness_pct;
            $changed['completeness_pct'] = $pct;
        }
        $person->forceFill(['completeness_pct' => $pct])->save();
        $this->audit->audit('person.updated', $person, before: $before, after: $changed, reason: "data request {$request->id}");
        ETag::touch('persons', $person->id);

        return $names;
    }

    private static function now(Person $person, string $field): ?string
    {
        $value = $person->getAttribute($field);

        return $field === 'birth_date' && $value !== null ? CarbonImmutable::parse($value)->format('Y-m-d') : ($value === null ? null : (string) $value);
    }
}
