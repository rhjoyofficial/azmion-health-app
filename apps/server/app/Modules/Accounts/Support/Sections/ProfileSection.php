<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\Areas\AreaTree;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Support\Erasure\ErasedRecord;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use Illuminate\Support\Facades\DB;

/**
 * `accounts.profile` (plan-WP-08 decisions 30 and 31): the person's own profile, NID and address, allergies, conditions
 * and privacy choices. Only rows of this one person; a doctor's name is never part of it.
 */
final class ProfileSection implements PersonDataSection
{
    public const string KEY = 'accounts.profile';

    private const string CLINICAL = 'kept restricted under the tombstone, BR-13, plan-WP-08 decision 33';

    public function __construct(private readonly AreaTree $areas) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['persons', 'person_identities', 'person_allergies', 'person_conditions', 'privacy_rules'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $person = Person::query()->findOrFail($personId);
        $identity = PersonIdentity::query()->where('person_id', $personId)->first();
        $place = $person->upazila_id === null ? null : $this->areas->findUpazila($person->upazila_id);
        $part = new SectionPart;
        $patient = "Patient/{$person->id}";

        $part->resource(array_filter([
            'resourceType' => 'Patient',
            'id' => $person->id,
            'name' => [['text' => $person->display_name]],
            'gender' => $person->sex,
            'birthDate' => SectionPart::day($person->birth_date),
            'communication' => [['language' => ['coding' => [['system' => 'urn:ietf:bcp:47', 'code' => $person->preferred_language]]], 'preferred' => true]],
            'identifier' => $identity?->nid_number_enc === null ? null : [['system' => 'urn:dorodi:nid', 'value' => $identity->nid_number_enc]],
            'address' => $identity?->address_enc === null && $place === null ? null : [array_filter([
                'text' => $identity?->address_enc,
                'district' => $place?->district->nameEn,
                'city' => $place?->upazila->nameEn,
                'state' => $place?->division->nameEn,
                'country' => 'BD',
            ], fn (mixed $value): bool => $value !== null)],
            'extension' => $person->blood_group === null ? null : [['url' => 'urn:dorodi:blood-group', 'valueString' => $person->blood_group]],
        ], fn (mixed $value): bool => $value !== null));
        $part->line('name', $person->display_name)
            ->line('birth_date', SectionPart::day($person->birth_date))
            ->line('sex', SectionPart::word("sex.{$person->sex}"))
            ->line('language', SectionPart::word("language.{$person->preferred_language}"))
            ->line('blood_group', $person->blood_group)
            ->line('nid', $identity?->nid_number_enc)
            ->line('address', $identity?->address_enc, $place?->upazila->nameEn, $place?->district->nameEn);

        foreach (PersonAllergy::query()->where('person_id', $personId)->orderBy('created_at')->orderBy('id')->get() as $allergy) {
            $part->resource(array_filter([
                'resourceType' => 'AllergyIntolerance',
                'id' => $allergy->id,
                'patient' => ['reference' => $patient],
                'code' => ['text' => $allergy->substance],
                'reaction' => $allergy->reaction_enc === null ? null : [array_filter([
                    'manifestation' => [['text' => $allergy->reaction_enc]],
                    'description' => $allergy->reaction_enc,
                    'severity' => in_array($allergy->severity, ['mild', 'moderate', 'severe'], true) ? $allergy->severity : null,
                ], fn (mixed $value): bool => $value !== null)],
                'recordedDate' => SectionPart::moment($allergy->created_at),
                'note' => [['text' => "source: {$allergy->source}"]],
            ], fn (mixed $value): bool => $value !== null));
            $part->line('allergy', $allergy->substance, $allergy->reaction_enc, SectionPart::word("severity.{$allergy->severity}"), SectionPart::word("source.{$allergy->source}"));
        }

        foreach (PersonCondition::query()->where('person_id', $personId)->orderBy('created_at')->orderBy('id')->get() as $condition) {
            $part->resource(array_filter([
                'resourceType' => 'Condition',
                'id' => $condition->id,
                'subject' => ['reference' => $patient],
                'code' => array_filter([
                    'text' => $condition->text_enc ?? $condition->code,
                    'coding' => $condition->code === null ? null : [['system' => 'http://id.who.int/icd/release/11/mms', 'code' => $condition->code]],
                ], fn (mixed $value): bool => $value !== null),
                'clinicalStatus' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-clinical', 'code' => $condition->status === 'resolved' ? 'resolved' : 'active']]],
                'onsetDateTime' => SectionPart::day($condition->onset_on),
                'recordedDate' => SectionPart::moment($condition->created_at),
            ], fn (mixed $value): bool => $value !== null));
            $part->line('condition', $condition->text_enc ?? $condition->code, SectionPart::word("condition.{$condition->status}"), SectionPart::day($condition->onset_on));
        }

        // A privacy rule hides the person's things from one family adult: their own choice, so their own data.
        $hidden = DB::table('privacy_rules as r')->join('persons as p', 'p.user_id', '=', 'r.hidden_from_user_id')
            ->where('r.person_id', $personId)->orderBy('p.display_name')->distinct()->pluck('p.display_name');
        foreach ($hidden as $name) {
            $part->line('hidden_from', (string) $name);
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $report = new ErasureReport;
        $report->anonymised('persons', 1, ErasedRecord::EMPTIED);
        $report->deleted('person_identities', ErasureLog::delete($ctx, 'person_identities', 'DELETE FROM person_identities WHERE person_id = ? RETURNING id', [$personId]));
        $report->deleted('person_allergies', ErasureLog::delete($ctx, 'person_allergies', "DELETE FROM person_allergies WHERE person_id = ? AND source = 'patient' RETURNING id", [$personId]));
        $report->kept('person_allergies', DB::table('person_allergies')->where('person_id', $personId)->count(), 'recorded in care: '.self::CLINICAL);
        // As PersonCondition::isFromPatient(): the table has no source, so who wrote it and where decides.
        $report->deleted('person_conditions', ErasureLog::delete($ctx, 'person_conditions', <<<'SQL'
            DELETE FROM person_conditions c USING users writer
            WHERE c.person_id = ? AND c.consult_id IS NULL AND writer.id = c.recorded_by AND writer.account_kind = 'patient'
            RETURNING c.id
            SQL, [$personId]));
        $report->kept('person_conditions', DB::table('person_conditions')->where('person_id', $personId)->count(), 'recorded in care: '.self::CLINICAL);
        $report->deleted('privacy_rules', ErasureLog::delete($ctx, 'privacy_rules', 'DELETE FROM privacy_rules WHERE person_id = ? RETURNING id', [$personId]));

        return $report;
    }
}
