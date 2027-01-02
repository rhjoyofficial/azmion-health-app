<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Actions\Family\AddDependant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccessLock;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\BirthDateTries;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\FamilySight;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\RelationshipAges;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Saves the profile fields of the own person or of a person the actor manages or cares for (plan-WP-08 decisions 5, 8
 * and 48; FR-ACC-02, FR-ACC-17). One transaction: the version check under the row lock (StaleWrite when another save
 * came first), the changed fields, the completeness, the new version, one audit row. A field the actor's basis may not
 * edit refuses the whole save (422 `field_not_allowed`), never in silence. A save that changes nothing writes nothing.
 */
final class UpdateProfile
{
    /** The fields this Action writes; allergies, conditions, the NID and the address have their own. */
    private const array FIELDS = ['display_name', 'birth_date', 'sex', 'upazila_id', 'preferred_language', 'blood_group'];

    public function __construct(
        private readonly PersonAccess $access,
        private readonly BirthDate $birthDate,
        private readonly ComputeCompleteness $completeness,
        private readonly ConsentRows $consent,
        private readonly RecordConsent $record,
        private readonly FamilySight $sight,
        private readonly RelationshipAges $ages,
        private readonly AccessLock $lock,
        private readonly BirthDateTries $tries,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, string|null>  $fields  column => value, checked by the Form Request; birth_date is Y-m-d
     * @param  string|null  $version  the version the form was opened with
     * @param  array<array-key, mixed>  $versions  document key => the version of the text the form showed
     * @param  bool  $declared  the declaration that an adult dependant agreed
     * @param  string|null  $shownLocale  the language of that text; null: the one of the request
     * @param  list<string>  $seenBy  the rows of the other adults of the family whose names stood beside the declaration
     * @return string the version after the save
     */
    public function handle(User $actor, string $personId, array $fields, ?string $version, array $versions = [], bool $declared = false, ?string $shownLocale = null, array $seenBy = []): string
    {
        $allowed = array_intersect(self::FIELDS, $this->access->editableFields($actor, $personId));
        if (array_diff(array_keys($fields), $allowed) !== []) {
            throw new AccountsProblem('field_not_allowed');
        }
        // Before the transaction, which may start again.
        if (isset($fields['birth_date']) && $fields['birth_date'] !== self::now(Person::query()->findOrFail($personId), 'birth_date')) {
            $this->tries->count($actor->id, $personId, $fields['birth_date']);
        }

        return DB::transaction(function () use ($actor, $personId, $fields, $version, $versions, $declared, $shownLocale, $seenBy): string {
            if (array_key_exists('birth_date', $fields)) {
                // A birth date is asked against the others of the family: their rows come before the one of the person.
                $this->lock->person($personId);
            }
            $current = ETag::check('persons', $personId, $version);
            $person = Person::query()->findOrFail($personId);
            $changed = array_filter($fields, fn (?string $value, string $field): bool => $value !== self::now($person, $field), ARRAY_FILTER_USE_BOTH);
            if (isset($changed['birth_date'])) {
                $birth = CarbonImmutable::parse($changed['birth_date'], 'UTC');
                $this->birthDate->assertPossible($birth);
                $this->ages->assertStillFits($person, $birth, $actor->id);
                if ($person->user_id === $actor->id) {
                    $this->birthDate->assertOwnAccountAge($birth);
                } elseif ($this->birthDate->hasOwnAccountAge($birth) && ! $this->consent->isGiven($person->id, AddDependant::DECLARATION)) {
                    $this->declare($actor, $person, $versions, $declared, $shownLocale, $seenBy);
                }
            }

            $before = array_map(fn (string $field): ?string => self::now($person, $field), array_combine(array_keys($changed), array_keys($changed)));
            $person->forceFill($changed);
            $pct = $this->completeness->handle($person)['pct'];
            if ($changed === [] && $pct === $person->completeness_pct) {
                return $current;
            }
            if ($pct !== $person->completeness_pct) {
                $before['completeness_pct'] = $person->completeness_pct;
                $changed['completeness_pct'] = $pct;
            }
            $person->forceFill(['completeness_pct' => $pct])->save();
            $this->audit->audit('person.updated', $person, before: $before, after: $changed);

            return ETag::touch('persons', $person->id);
        }, 2);
    }

    /**
     * Decision 13 for an edit: the new birth date makes this dependant an adult, so whoever manages them declares, on this
     * form and in this transaction, that they agreed; a refused save writes neither (review RW8A-SEC, M1).
     *
     * @param  array<array-key, mixed>  $versions
     * @param  list<string>  $seenBy
     */
    private function declare(User $actor, Person $person, array $versions, bool $declared, ?string $shownLocale, array $seenBy): void
    {
        if (! $declared) {
            throw new AccountsProblem('declaration_required', 422, 'declaration');
        }
        $document = $this->consent->held($shownLocale, AddDependant::DECLARATION)->firstOrFail();
        ConsentRows::assertVersion($document, $versions);
        $named = FamilySight::assertShown($this->sight->othersOf($actor, $person->id), $seenBy, 'declaration');
        $this->record->handle($person->id, $document, 'given', 'in_app_tick', 'dependant', $actor, seenBy: $named);
    }

    private static function now(Person $person, string $field): ?string
    {
        $value = $person->getAttribute($field);

        return $field === 'birth_date' && $value !== null ? CarbonImmutable::parse($value)->format('Y-m-d') : ($value === null ? null : (string) $value);
    }
}
