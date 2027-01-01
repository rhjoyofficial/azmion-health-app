<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\RowVersion;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\EmergencyAccess;
use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MoveFixtures;

/*
 * M02 Accounts, family and consent (spec/02 section 3, plan-WP-03 step 5), plus the two M01 tables that point at
 * persons (emergency_accesses, export_jobs): what the database itself refuses.
 */

/**
 * A family with a holder and one dependant, both active.
 *
 * @return array{FamilyGroup, FamilyMember, FamilyMember}
 */
function accountsMakeFamily(): array
{
    $group = FamilyGroup::factory()->create();
    $holder = FamilyMember::factory()->holder()->create(['family_group_id' => $group->id]);
    $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id]);

    return [$group, $holder, $child];
}

/** A consent record of $person for $document at $minute minutes after a fixed start (defined order). */
function accountsConsent(Person $person, ConsentDocument $document, int $minute, string $action = 'given'): ConsentRecord
{
    return ConsentRecord::factory()->create([
        'person_id' => $person->id,
        'consent_document_id' => $document->id,
        'action' => $action,
        'recorded_at' => CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC')->addMinutes($minute),
    ]);
}

describe('persons', function (): void {
    it('refuses values outside the spec lists and ranges', function (array $row, string $constraint): void {
        schemaRefuses(fn () => Person::factory()->create($row), $constraint);
    })->with([
        'sex' => [['sex' => 'x'], 'persons_sex_check'],
        'language' => [['preferred_language' => 'fr'], 'persons_preferred_language_check'],
        'blood group' => [['blood_group' => 'C+'], 'persons_blood_group_check'],
        'completeness over 100' => [['completeness_pct' => 101], 'persons_completeness_pct_check'],
        'completeness below 0' => [['completeness_pct' => -1], 'persons_completeness_pct_check'],
        'no birth date' => [['birth_date' => null], 'persons_birth_date_check'],
    ]);

    it('lets only an erased profile (tombstone) go without a birth date', function (): void {
        schemaAccepts(fn () => Person::factory()->create([
            'birth_date' => null, 'display_name' => 'Erased person', 'erased_at' => now(),
        ]));
    });

    it('keeps one profile per login, and many dependants without one', function (): void {
        $person = Person::factory()->create();
        schemaRefuses(fn () => Person::factory()->create(['user_id' => $person->user_id]), 'persons_user_id_unique');

        Person::factory()->dependant()->create();
        schemaAccepts(fn () => Person::factory()->dependant()->create());
    });

    it('refuses a doctor, staff or partner login as persons.user_id (plan-WP-03 decision 4)', function (string $kind): void {
        $user = User::factory()->kind($kind)->create();
        schemaRefuses(fn () => Person::factory()->create(['user_id' => $user->id]), "persons.user_id needs a patient account, user {$user->id} is {$kind}");
    })->with(['doctor', 'staff', 'partner']);

    it('accepts a patient login, and refuses moving a profile onto another kind by UPDATE', function (): void {
        $person = Person::factory()->dependant()->create();
        $patient = User::factory()->create();
        $doctor = User::factory()->kind('doctor')->create();

        schemaRefuses(fn () => $person->update(['user_id' => $doctor->id]), 'persons.user_id needs a patient account');
        schemaAccepts(fn () => $person->update(['user_id' => $patient->id]));
    });

    it('refuses changing the kind of a login that has a patient profile', function (): void {
        $person = Person::factory()->create();
        $user = User::query()->findOrFail($person->user_id);

        schemaRefuses(fn () => $user->update(['account_kind' => 'doctor']), 'has a patient profile');
    });

    it('refuses deleting a person who has consent records or a family membership (FK RESTRICT)', function (): void {
        $consenting = ConsentRecord::factory()->create()->person_id;
        $member = FamilyMember::factory()->create()->person_id;

        schemaRefuses(fn () => DB::table('persons')->where('id', $consenting)->delete(), 'consent_records_person_id_foreign');
        schemaRefuses(fn () => DB::table('persons')->where('id', $member)->delete(), 'family_members_person_id_foreign');
    });

    it('removes identity, allergies and conditions with the person (CASCADE inside the profile)', function (): void {
        $person = Person::factory()->create();
        PersonIdentity::factory()->create(['person_id' => $person->id]);
        PersonAllergy::factory()->create(['person_id' => $person->id]);
        PersonCondition::factory()->create(['person_id' => $person->id]);

        DB::table('persons')->where('id', $person->id)->delete();

        expect(DB::table('person_identities')->where('person_id', $person->id)->exists())->toBeFalse()
            ->and(DB::table('person_allergies')->where('person_id', $person->id)->exists())->toBeFalse()
            ->and(DB::table('person_conditions')->where('person_id', $person->id)->exists())->toBeFalse();
    });
});

describe('person_identities', function (): void {
    it('stores the NID encrypted with a 32-byte blind index, one identity per person and per NID', function (): void {
        $identity = PersonIdentity::factory()->nid('1990123456789')->create();
        $raw = DB::table('person_identities')->where('id', $identity->id)->first();

        expect($raw->nid_number_enc)->not->toContain('1990123456789')
            ->and($identity->fresh()?->nid_number_enc)->toBe('1990123456789')
            ->and($identity->fresh()?->nid_hash)->toBe(BlindIndex::of(BlindIndex::NID, '1990123456789'));

        schemaRefuses(fn () => PersonIdentity::factory()->nid('1990123456789')->create(), 'person_identities_nid_hash_unique');
        schemaRefuses(fn () => PersonIdentity::factory()->create(['person_id' => $identity->person_id]), 'person_identities_person_id_unique');
    });

    it('refuses a blind index that is not 32 bytes, and an NID without its index', function (): void {
        schemaRefuses(fn () => PersonIdentity::factory()->create(['nid_hash' => random_bytes(16)]), 'person_identities_nid_hash_check');
        schemaRefuses(fn () => PersonIdentity::factory()->create(['nid_hash' => null]), 'person_identities_nid_pair_check');
        schemaAccepts(fn () => PersonIdentity::factory()->create(['nid_number_enc' => null, 'nid_hash' => null]));
    });
});

describe('person_allergies and person_conditions', function (): void {
    it('refuses values outside the spec lists', function (string $model, array $row, string $constraint): void {
        schemaRefuses(fn () => $model::factory()->create($row), $constraint);
    })->with([
        'allergy severity' => [PersonAllergy::class, ['severity' => 'fatal'], 'person_allergies_severity_check'],
        'allergy source' => [PersonAllergy::class, ['source' => 'lab'], 'person_allergies_source_check'],
        'condition status' => [PersonCondition::class, ['status' => 'cured'], 'person_conditions_status_check'],
    ]);

    it('stores the reaction and condition text encrypted', function (): void {
        $allergy = PersonAllergy::factory()->create(['reaction_enc' => 'Hives']);
        $condition = PersonCondition::factory()->create(['text_enc' => 'Asthma']);

        expect(DB::table('person_allergies')->where('id', $allergy->id)->value('reaction_enc'))->not->toContain('Hives')
            ->and(DB::table('person_conditions')->where('id', $condition->id)->value('text_enc'))->not->toContain('Asthma')
            ->and($condition->fresh()?->text_enc)->toBe('Asthma');
    });
});

describe('family_groups and family_members', function (): void {
    it('refuses a group of zero members and unknown member roles', function (): void {
        schemaRefuses(fn () => FamilyGroup::factory()->create(['max_members_snapshot' => 0]), 'family_groups_max_members_snapshot_check');
        schemaRefuses(fn () => FamilyMember::factory()->create(['member_role' => 'guest']), 'family_members_member_role_check');
    });

    it('never lets a dependant manage dependants', function (): void {
        [$group] = accountsMakeFamily();
        schemaRefuses(fn () => FamilyMember::factory()->dependant()->create([
            'family_group_id' => $group->id, 'can_manage_dependants' => true,
        ]), 'family_members_dependant_manage_check');
    });

    it('keeps one active membership per person and group, and allows rejoining after leaving', function (): void {
        $group = FamilyGroup::factory()->create();
        $first = FamilyMember::factory()->holder()->create(['family_group_id' => $group->id]);
        $adult = FamilyMember::factory()->create(['family_group_id' => $group->id]);

        schemaRefuses(fn () => FamilyMember::factory()->create(['family_group_id' => $group->id, 'person_id' => $adult->person_id]), 'family_members_active_unique');

        $adult->update(['left_at' => now()]);
        schemaAccepts(fn () => FamilyMember::factory()->create(['family_group_id' => $group->id, 'person_id' => $adult->person_id]));
        expect($first->exists)->toBeTrue();
    });

    it('lets an adult be active in several groups, a dependant in only one (RT-30)', function (): void {
        [, $holder, $child] = accountsMakeFamily();
        [$otherGroup] = accountsMakeFamily();

        schemaAccepts(fn () => FamilyMember::factory()->create(['family_group_id' => $otherGroup->id, 'person_id' => $holder->person_id]));
        schemaRefuses(fn () => FamilyMember::factory()->dependant()->create([
            'family_group_id' => $otherGroup->id, 'person_id' => $child->person_id,
        ]), 'family_members_dependant_unique');
    });
});

describe('last-adult rule (G12)', function (): void {
    it('refuses the last adult leaving while a dependant remains', function (): void {
        [, $holder] = accountsMakeFamily();
        schemaRefuses(fn () => $holder->update(['left_at' => now()]), 'last-adult rule');
    });

    it('refuses deleting the last adult row, demoting it, or moving it to another group', function (): void {
        [, $holder] = accountsMakeFamily();
        $elsewhere = FamilyGroup::factory()->create();

        schemaRefuses(fn () => DB::table('family_members')->where('id', $holder->id)->delete(), 'last-adult rule');
        schemaRefuses(fn () => $holder->update(['member_role' => 'dependant', 'can_manage_dependants' => false]), 'last-adult rule');
        schemaRefuses(fn () => $holder->update(['family_group_id' => $elsewhere->id]), 'last-adult rule');
    });

    it('refuses a dependant in a group with no active adult', function (): void {
        $group = FamilyGroup::factory()->create();
        schemaRefuses(fn () => FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id]), 'last-adult rule');
    });

    it('lets the holder leave once another adult is active, or once the dependants have left', function (): void {
        [$group, $holder] = accountsMakeFamily();
        FamilyMember::factory()->adult()->create(['family_group_id' => $group->id]);
        schemaAccepts(fn () => $holder->update(['left_at' => now()]));

        [, $holder2, $child2] = accountsMakeFamily();
        $child2->update(['left_at' => now()]);
        schemaAccepts(fn () => $holder2->update(['left_at' => now()]));
    });

    it('never lets a whole group go with its members (plan-WP-08 decision 12: RESTRICT, no cascade)', function (): void {
        [$group] = accountsMakeFamily();
        schemaRefuses(fn () => DB::table('family_groups')->where('id', $group->id)->delete(), 'family_members_family_group_id_foreign');
        expect(DB::table('family_members')->where('family_group_id', $group->id)->count())->toBe(2);
    });
});

describe('caregiver_links', function (): void {
    it('refuses unknown statuses and a second open link for the same pair', function (): void {
        schemaRefuses(fn () => CaregiverLink::factory()->create(['status' => 'pending']), 'caregiver_links_status_check');

        $link = CaregiverLink::factory()->create();
        schemaRefuses(fn () => CaregiverLink::factory()->active()->create([
            'person_id' => $link->person_id, 'caregiver_user_id' => $link->caregiver_user_id,
        ]), 'caregiver_links_open_unique');

        $link->update(['status' => 'revoked', 'revoked_at' => now()]);
        schemaAccepts(fn () => CaregiverLink::factory()->create([
            'person_id' => $link->person_id, 'caregiver_user_id' => $link->caregiver_user_id,
        ]));
    });
});

describe('access_grants and privacy_rules', function (): void {
    it('refuses grants outside the spec lists and rules', function (array $row, string $constraint): void {
        schemaRefuses(fn () => AccessGrant::factory()->create($row), $constraint);
    })->with([
        'grantee type' => [['grantee_type' => 'partner'], 'access_grants_grantee_type_check'],
        'scope' => [['scope' => 'everything'], 'access_grants_scope_check'],
        'doctor share without end' => [['grantee_type' => 'doctor'], 'access_grants_doctor_valid_until_check'],
        'item type without id' => [['scope' => 'vault_item', 'item_type' => 'vault_items'], 'access_grants_item_pair_check'],
        'item on another scope' => [['item_type' => 'vault_items', 'item_id' => '019b1000-0000-7000-8000-0000000000aa'], 'access_grants_vault_item_check'],
        'vault item without item' => [['scope' => 'vault_item'], 'access_grants_vault_item_check'],
        'ends before it starts' => [['valid_until' => '2026-01-01 00:00:00+00', 'valid_from' => '2026-02-01 00:00:00+00'], 'access_grants_window_check'],
    ]);

    it('accepts a time-limited doctor share and a single vault item share', function (): void {
        schemaAccepts(fn () => AccessGrant::factory()->doctorShare()->create());
        schemaAccepts(fn () => AccessGrant::factory()->create([
            'scope' => 'vault_item', 'item_type' => 'vault_items', 'item_id' => '019b1000-0000-7000-8000-0000000000aa',
        ]));
    });

    it('keeps one privacy rule per item and viewer, NULL viewer included', function (): void {
        $rule = PrivacyRule::factory()->create();
        $same = ['person_id' => $rule->person_id, 'item_type' => $rule->item_type, 'item_id' => $rule->item_id];

        schemaRefuses(fn () => PrivacyRule::factory()->create($same), 'privacy_rules_unique');
        schemaAccepts(fn () => PrivacyRule::factory()->create([...$same, 'hidden_from_user_id' => User::factory()->create()->id]));
    });
});

describe('consent_documents', function (): void {
    it('refuses values outside the spec lists', function (array $row, string $constraint): void {
        schemaRefuses(fn () => ConsentDocument::factory()->create($row), $constraint);
    })->with([
        'audience' => [['audience' => 'staff'], 'consent_documents_audience_check'],
        'locale' => [['locale' => 'hi'], 'consent_documents_locale_check'],
        'tick 3' => [['signup_tick' => 3], 'consent_documents_signup_tick_check'],
        'status' => [['status' => 'live', 'published_at' => '2026-12-01 10:00:00+00'], 'consent_documents_status_check'],
        'unknown purpose' => [['purposes' => ['terms', 'marketing']], 'consent_documents_purposes_check'],
        'no purpose' => [['purposes' => []], 'consent_documents_purposes_check'],
        'version 0' => [['version' => 0], 'consent_documents_version_check'],
        'published without time' => [['status' => 'published'], 'consent_documents_published_check'],
    ]);

    it('keeps one text per key, version and locale', function (): void {
        $doc = ConsentDocument::factory()->create(['key' => 'privacy', 'version' => 3, 'locale' => 'bn']);
        schemaRefuses(fn () => ConsentDocument::factory()->create(['key' => 'privacy', 'version' => 3, 'locale' => 'bn']), 'consent_documents_key_version_locale_unique');
        schemaAccepts(fn () => ConsentDocument::factory()->create(['key' => 'privacy', 'version' => 3, 'locale' => 'en']));
        expect($doc->exists)->toBeTrue();
    });

    it('freezes a published text: no edit of its words or identity', function (string $column, mixed $value): void {
        $doc = ConsentDocument::factory()->published()->create();
        schemaRefuses(fn () => $doc->update([$column => $value]), 'its text is frozen');
    })->with([
        ['title', 'New title'],
        ['body', 'New body'],
        ['version', 999_999_999],
        ['key', 'privacy'],
        ['locale', 'en'],
        ['audience', 'doctor'],
        ['purposes', ['terms']],
        ['is_required', false],
        ['signup_tick', 2],
    ]);

    it('lets a published text be retired, never edited back to draft, republished or deleted', function (): void {
        $doc = ConsentDocument::factory()->published()->create();

        schemaRefuses(fn () => $doc->update(['status' => 'draft']), 'cannot go from published to draft');
        schemaRefuses(fn () => DB::table('consent_documents')->where('id', $doc->id)->delete(), 'cannot be deleted');
        schemaAccepts(fn () => $doc->update(['status' => 'retired']));
        schemaRefuses(fn () => $doc->update(['status' => 'published']), 'cannot go from retired to published');
        schemaRefuses(fn () => $doc->update(['body' => 'x']), 'its text is frozen');
    });

    it('lets a draft be edited and deleted', function (): void {
        $doc = ConsentDocument::factory()->create();
        schemaAccepts(fn () => $doc->update(['body' => 'Better words.']));
        schemaAccepts(fn () => $doc->delete());
    });

    it('reads purposes back as a list', function (): void {
        $doc = ConsentDocument::factory()->create(['purposes' => ['offers', 'improvement']]);
        expect($doc->fresh()?->purposes)->toBe(['offers', 'improvement']);
    });
});

describe('consent_records', function (): void {
    it('refuses values outside the spec lists', function (array $row, string $constraint): void {
        schemaRefuses(fn () => ConsentRecord::factory()->create($row), $constraint);
    })->with([
        'method' => [['method' => 'email'], 'consent_records_method_check'],
        'action' => [['action' => 'paused'], 'consent_records_action_check'],
        'context' => [['context' => 'marketing'], 'consent_records_context_check'],
        'purpose' => [['purpose' => 'marketing'], 'consent_records_purpose_check'],
        'verbal outside a consult' => [['method' => 'doctor_verbal', 'recording_offset_ms' => 1000], 'consent_records_doctor_verbal_check'],
        'verbal without recording offset' => [['method' => 'doctor_verbal', 'context' => 'consult'], 'consent_records_doctor_verbal_check'],
        'patient code without proof' => [['method' => 'patient_otp'], 'consent_records_patient_otp_check'],
        'negative offset' => [['recording_offset_ms' => -1], 'consent_records_recording_offset_check'],
        'target type without id' => [['target_type' => 'partners'], 'consent_records_target_pair_check'],
    ]);

    it('accepts a spoken consent in a consult and a patient-code consent with proof (RT-03, RT-40)', function (): void {
        schemaAccepts(fn () => ConsentRecord::factory()->create(['method' => 'doctor_verbal', 'context' => 'consult', 'recording_offset_ms' => 61_000, 'heard_by_doctor_id' => Doctor::factory()]));
        schemaAccepts(fn () => ConsentRecord::factory()->create(['method' => 'patient_otp', 'context' => 'consult', 'proof_ref' => 'sha256:ab12']));
    });

    it('is append-only: UPDATE, DELETE and TRUNCATE are refused by the database', function (): void {
        $record = ConsentRecord::factory()->create();

        schemaRefuses(fn () => DB::table('consent_records')->where('id', $record->id)->update(['action' => 'withdrawn']), 'append-only table consent_records');
        schemaRefuses(fn () => DB::table('consent_records')->where('id', $record->id)->delete(), 'append-only table consent_records');
        // Other tables point at consent_records, so a plain TRUNCATE is refused by PostgreSQL's FK rule first; CASCADE reaches
        // the append-only triggers, which refuse it (on this table or on a referencing log table).
        schemaRefuses(fn () => DB::statement('TRUNCATE consent_records'), 'cannot truncate a table referenced in a foreign key');
        schemaRefuses(fn () => DB::statement('TRUNCATE consent_records CASCADE'), 'TRUNCATE refused');
    });

    it('refuses deleting a document that a record pins', function (): void {
        $record = ConsentRecord::factory()->create();
        schemaRefuses(fn () => DB::table('consent_documents')->where('id', $record->consent_document_id)->delete(), 'cannot be deleted');
    });
});

describe('consent_current view', function (): void {
    it('shows the latest record per person and key, with the document it pinned', function (): void {
        $ana = Person::factory()->create();
        $bob = Person::factory()->create();
        $termsV1 = ConsentDocument::factory()->published()->create(['key' => 'terms', 'version' => 1]);
        // One published version per key and language (plan-WP-08 decision 25): v1 is retired before v2 is published.
        $termsV1->update(['status' => 'retired']);
        $termsV2 = ConsentDocument::factory()->published()->create(['key' => 'terms', 'version' => 2]);
        $offers = ConsentDocument::factory()->published()->create(['key' => 'offers', 'version' => 1, 'purposes' => ['offers'], 'signup_tick' => 2]);

        accountsConsent($ana, $termsV1, 1);
        $anaTerms = accountsConsent($ana, $termsV2, 5);
        accountsConsent($ana, $offers, 2);
        $anaOffers = accountsConsent($ana, $offers, 3, 'withdrawn');
        $bobTerms = accountsConsent($bob, $termsV1, 9);

        $rows = DB::table('consent_current')->orderBy('key')->get()->groupBy('person_id');

        expect($rows[$ana->id]->pluck('consent_record_id', 'key')->all())->toBe(['offers' => $anaOffers->id, 'terms' => $anaTerms->id])
            ->and($rows[$ana->id]->firstWhere('key', 'offers')->action)->toBe('withdrawn')
            ->and($rows[$ana->id]->firstWhere('key', 'terms')->version)->toBe(2)
            ->and($rows[$bob->id]->pluck('consent_record_id', 'key')->all())->toBe(['terms' => $bobTerms->id]);
    });
});

describe('consent_current per purpose', function (): void {
    it('keeps a one-purpose withdrawal apart from the whole document (RT-42, CR-07)', function (): void {
        $ana = Person::factory()->create();
        $terms = ConsentDocument::factory()->published()->create(['key' => 'terms', 'version' => 1]);

        $whole = accountsConsent($ana, $terms, 1);
        $aiOff = ConsentRecord::factory()->create([
            'person_id' => $ana->id, 'consent_document_id' => $terms->id, 'action' => 'withdrawn', 'purpose' => 'ai_listening',
            'context' => 'settings', 'recorded_at' => CarbonImmutable::parse('2026-12-01 10:05:00', 'UTC'),
        ]);

        $rows = DB::table('consent_current')->where('person_id', $ana->id)->get();

        expect($rows)->toHaveCount(2)
            ->and($rows->firstWhere('purpose', null)->consent_record_id)->toBe($whole->id)
            ->and($rows->firstWhere('purpose', null)->action)->toBe('given')
            ->and($rows->firstWhere('purpose', 'ai_listening')->consent_record_id)->toBe($aiOff->id)
            ->and($rows->firstWhere('purpose', 'ai_listening')->action)->toBe('withdrawn');
    });
});

describe('phone_change_requests and data_rights_requests', function (): void {
    it('refuses values outside the spec lists and malformed phone hashes', function (string $model, array $row, string $constraint): void {
        schemaRefuses(fn () => $model::factory()->create($row), $constraint);
    })->with([
        'phone method' => [PhoneChangeRequest::class, ['method' => 'email'], 'phone_change_requests_method_check'],
        'phone status' => [PhoneChangeRequest::class, ['status' => 'open'], 'phone_change_requests_status_check'],
        'old hash length' => [PhoneChangeRequest::class, ['old_phone_hash' => 'short'], 'phone_change_requests_old_phone_hash_check'],
        'new hash length' => [PhoneChangeRequest::class, ['new_phone_hash' => 'short'], 'phone_change_requests_new_phone_hash_check'],
        'rights type' => [DataRightsRequest::class, ['type' => 'transfer'], 'data_rights_requests_type_check'],
        'rights status' => [DataRightsRequest::class, ['status' => 'closed'], 'data_rights_requests_status_check'],
    ]);

    it('refuses moving a login to the number it already has', function (): void {
        $hash = BlindIndex::of(BlindIndex::PHONE, '+8801711000009');
        schemaRefuses(fn () => PhoneChangeRequest::factory()->create(['old_phone_hash' => $hash, 'new_phone_hash' => $hash]), 'phone_change_requests_new_phone_check');
    });

    it('stores request details encrypted and forgets a deleted export job (SET NULL)', function (): void {
        $job = ExportJob::factory()->create();
        $request = DataRightsRequest::factory()->create(['export_job_id' => $job->id, 'details_enc' => 'Please send my records']);

        expect(DB::table('data_rights_requests')->where('id', $request->id)->value('details_enc'))->not->toContain('records');

        $job->delete();
        expect($request->fresh()?->export_job_id)->toBeNull();
    });
});

describe('emergency_accesses', function (): void {
    it('refuses values outside the spec lists and rules', function (array $row, string $constraint): void {
        schemaRefuses(fn () => EmergencyAccess::factory()->create($row), $constraint);
    })->with([
        'actor role' => [['actor_role' => 'doctor'], 'emergency_accesses_actor_role_check'],
        'context type' => [['context_type' => 'booking'], 'emergency_accesses_context_type_check'],
        'reason under 20 characters' => [['reason' => str_repeat('a', 19)], 'emergency_accesses_reason_check'],
        'expires before it opens' => [['opened_at' => '2026-12-01 10:00:00+00', 'expires_at' => '2026-12-01 10:00:00+00'], 'emergency_accesses_expires_at_check'],
        'review outcome' => [['reviewed_at' => '2026-12-02 10:00:00+00', 'review_outcome' => 'fine'], 'emergency_accesses_review_outcome_check'],
        'review time without outcome' => [['reviewed_at' => '2026-12-02 10:00:00+00'], 'emergency_accesses_review_pair_check'],
    ]);

    it('accepts a reason of exactly 20 characters', function (): void {
        schemaAccepts(fn () => EmergencyAccess::factory()->create(['reason' => str_repeat('a', 20)]));
    });

    it('refuses DELETE, TRUNCATE and any change outside the review columns', function (): void {
        $access = EmergencyAccess::factory()->create();

        schemaRefuses(fn () => DB::table('emergency_accesses')->where('id', $access->id)->delete(), 'append-only table emergency_accesses: DELETE refused');
        // Other tables point at emergency_accesses, so a plain TRUNCATE is refused by PostgreSQL's FK rule first; CASCADE reaches
        // the append-only triggers, which refuse it (on this table or on a referencing log table).
        schemaRefuses(fn () => DB::statement('TRUNCATE emergency_accesses'), 'cannot truncate a table referenced in a foreign key');
        schemaRefuses(fn () => DB::statement('TRUNCATE emergency_accesses CASCADE'), 'TRUNCATE refused');
        schemaRefuses(fn () => $access->update(['reason' => 'A different reason written afterwards']), 'only the review columns');
        schemaRefuses(fn () => $access->update(['expires_at' => now()->addDay()]), 'only the review columns');
    });

    it('lets the review and the patient notice be written once, never changed', function (): void {
        $access = EmergencyAccess::factory()->create();
        $admin = User::factory()->kind('staff')->create();

        schemaAccepts(fn () => $access->update(['patient_notified_at' => now()]));
        schemaAccepts(fn () => $access->update(['reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_outcome' => 'justified']));

        schemaRefuses(fn () => $access->update(['review_outcome' => 'not_justified']), 'emergency_accesses.review_outcome is set once');
        schemaRefuses(fn () => $access->update(['reviewed_by' => User::factory()->kind('staff')->create()->id]), 'emergency_accesses.reviewed_by is set once');
        schemaRefuses(fn () => DB::table('emergency_accesses')->where('id', $access->id)->update(['patient_notified_at' => null]), 'emergency_accesses.patient_notified_at is set once');
    });

    it('refuses deleting a person who has an emergency access (FK RESTRICT)', function (): void {
        $access = EmergencyAccess::factory()->create();
        schemaRefuses(fn () => DB::table('persons')->where('id', $access->person_id)->delete(), 'emergency_accesses_person_id_foreign');
    });
});

describe('export_jobs', function (): void {
    it('refuses values outside the spec lists', function (array $row, string $constraint): void {
        schemaRefuses(fn () => ExportJob::factory()->create($row), $constraint);
    })->with([
        'kind' => [['kind' => 'csv'], 'export_jobs_kind_check'],
        'status' => [['status' => 'done'], 'export_jobs_status_check'],
        'row count' => [['row_count' => -1], 'export_jobs_row_count_check'],
    ]);

    it('refuses deleting a person who has an export (FK RESTRICT)', function (): void {
        $job = ExportJob::factory()->create();
        schemaRefuses(fn () => DB::table('persons')->where('id', $job->person_id)->delete(), 'export_jobs_person_id_foreign');
    });
});

describe('consent and emergency gaps (verifier round 1)', function (): void {
    it('refuses retiring a draft that was never published', function (): void {
        $draft = ConsentDocument::factory()->create();

        schemaRefuses(fn () => $draft->update(['status' => 'retired']), 'cannot go from draft to retired');
    });

    it('refuses changing the id of a published text', function (): void {
        $doc = ConsentDocument::factory()->published()->create();

        schemaRefuses(fn () => DB::table('consent_documents')->where('id', $doc->id)->update(['id' => DB::raw('uuidv7()')]), 'its text is frozen');
    });

    it('refuses an emergency access stored as reviewed with no reviewer', function (): void {
        schemaRefuses(fn () => EmergencyAccess::factory()->create([
            'reviewed_at' => now(), 'review_outcome' => 'justified', 'reviewed_by' => null,
        ]), 'emergency_accesses_reviewer_check');
    });
});

describe('consent text inserted as retired (verifier round 2)', function (): void {
    it('refuses storing a text as retired without publishing it first', function (): void {
        schemaRefuses(fn () => ConsentDocument::factory()->create(['status' => 'retired', 'published_at' => now()]), 'cannot be stored as retired');
    });
});

/*
 * plan-WP-08 step 1: the nine migrations 2026_12_22_003000 to 003080, each guard refused and allowed in raw SQL, the
 * deferred ones fired with SET CONSTRAINTS ALL IMMEDIATE, every status of a status-keyed partial UNIQUE tried, each
 * test value breaking exactly one CHECK. Helpers carry the prefix wp08Schema (Pest helpers are global).
 */

/**
 * A family group with its live holder row, which the group points at (holder_member_id).
 *
 * @return array{group: FamilyGroup, holder: FamilyMember}
 */
function wp08SchemaFamily(int $max = 6): array
{
    $group = FamilyGroup::factory()->create(['max_members_snapshot' => $max]);
    $holder = FamilyMember::factory()->holder()->create(['family_group_id' => $group->id]);

    return ['group' => $group->refresh(), 'holder' => $holder];
}

/** 32 random bytes as hex: a hash or a blind index as a raw insert writes it (decode(?, 'hex')). */
function wp08SchemaHex(): string
{
    return bin2hex(random_bytes(32));
}

/**
 * Inserts one account_invitations row by raw SQL (a family_adult invitation unless overridden) and returns its id.
 * Hashes are given as hex; `scopes` as a PostgreSQL array literal.
 *
 * @param  array<string, mixed>  $row
 */
function wp08SchemaInvite(array $row): string
{
    $row += [
        'kind' => 'family_adult', 'phone_hash' => wp08SchemaHex(), 'phone_last3' => '123', 'family_group_id' => null,
        'person_id' => null, 'relationship' => null, 'scopes' => null, 'invite_code_hash' => wp08SchemaHex(),
        'code_attempts' => 0, 'invited_by' => null, 'status' => 'pending', 'expires_at' => '7 days',
        'responded_at' => null, 'accepted_user_id' => null,
    ];
    $row['invited_by'] ??= User::factory()->create()->id;

    return (string) DB::selectOne(
        "INSERT INTO account_invitations (kind, phone_hash, phone_last3, family_group_id, person_id, relationship, scopes,
            invite_code_hash, code_attempts, invited_by, status, expires_at, responded_at, accepted_user_id)
         VALUES (?, decode(?, 'hex'), ?, ?, ?, ?, ?::text[], decode(?, 'hex'), ?, ?, ?, now() + ?::interval, ?, ?) RETURNING id",
        [$row['kind'], $row['phone_hash'], $row['phone_last3'], $row['family_group_id'], $row['person_id'], $row['relationship'],
            $row['scopes'], $row['invite_code_hash'], $row['code_attempts'], $row['invited_by'], $row['status'], $row['expires_at'],
            $row['responded_at'], $row['accepted_user_id']],
    )->id;
}

/**
 * The quoted values of a CHECK as PostgreSQL prints it (CHECK ((x = ANY (ARRAY['a'::text, ...])))), in order.
 *
 * @return list<string>
 */
function wp08SchemaCheckValues(string $constraint): array
{
    $definition = (string) DB::selectOne('SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = ?', [$constraint])->def;
    preg_match_all("/'([a-z_0-9]+)'::text/", $definition, $matches);

    return $matches[1];
}

/** Runs a WP-08 migration's down() inside the test transaction (DDL is transactional, so the rollback undoes it). */
function wp08SchemaDown(string $file): void
{
    $migration = require database_path("migrations/{$file}.php");
    $migration->down();
}

describe('WP-08 account_invitations (decision 14)', function (): void {
    it('refuses invitation values outside the lists and the per-kind rules, one CHECK each', function (array $row, string $constraint): void {
        $family = wp08SchemaFamily();
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);
        $user = User::factory()->create()->id;
        $row = array_map(fn (mixed $value): mixed => match ($value) {
            ':group' => $family['group']->id, ':person' => $child->person_id, ':user' => $user, ':now' => now(), default => $value,
        }, $row);

        schemaRefuses(fn () => wp08SchemaInvite($row), $constraint);
    })->with([
        'kind' => [['kind' => 'friend', 'family_group_id' => ':group'], 'account_invitations_kind_check'],
        'status' => [['family_group_id' => ':group', 'status' => 'waiting'], 'account_invitations_status_check'],
        'phone hash length' => [['family_group_id' => ':group', 'phone_hash' => 'abcd'], 'account_invitations_phone_hash_check'],
        'last three digits' => [['family_group_id' => ':group', 'phone_last3' => '12a'], 'account_invitations_phone_last3_check'],
        'code hash length' => [['family_group_id' => ':group', 'invite_code_hash' => 'abcd'], 'account_invitations_invite_code_hash_check'],
        'code attempts' => [['family_group_id' => ':group', 'code_attempts' => -1], 'account_invitations_code_attempts_check'],
        'relationship' => [['family_group_id' => ':group', 'relationship' => 'cousin'], 'account_invitations_relationship_check'],
        'caregiver scope' => [['kind' => 'caregiver', 'person_id' => ':person', 'scopes' => '{everything}'], 'account_invitations_scopes_check'],
        'family adult without a code' => [['family_group_id' => ':group', 'invite_code_hash' => null], 'account_invitations_family_adult_check'],
        'family adult naming a person' => [['family_group_id' => ':group', 'person_id' => ':person'], 'account_invitations_family_adult_check'],
        'caregiver without scopes' => [['kind' => 'caregiver', 'person_id' => ':person'], 'account_invitations_caregiver_check'],
        'caregiver naming a group' => [['kind' => 'caregiver', 'person_id' => ':person', 'family_group_id' => ':group', 'scopes' => '{bookings}'], 'account_invitations_caregiver_check'],
        'own account with a code' => [['kind' => 'own_account', 'family_group_id' => ':group', 'person_id' => ':person'], 'account_invitations_own_account_check'],
        'own account without its dependant' => [['kind' => 'own_account', 'family_group_id' => ':group', 'invite_code_hash' => null], 'account_invitations_own_account_check'],
        'accepted with no answer time' => [['family_group_id' => ':group', 'status' => 'accepted', 'accepted_user_id' => ':user'], 'account_invitations_responded_check'],
        'accepted with no accepter' => [['family_group_id' => ':group', 'status' => 'accepted', 'responded_at' => ':now'], 'account_invitations_accepted_user_check'],
        'an accepter on a pending row' => [['family_group_id' => ':group', 'accepted_user_id' => ':user'], 'account_invitations_accepted_user_check'],
    ]);

    it('accepts each kind with exactly its columns', function (): void {
        $family = wp08SchemaFamily();
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);

        schemaAccepts(fn () => wp08SchemaInvite(['family_group_id' => $family['group']->id, 'relationship' => 'spouse']));
        schemaAccepts(fn () => wp08SchemaInvite(['kind' => 'caregiver', 'person_id' => $child->person_id, 'scopes' => '{}']));
        schemaAccepts(fn () => wp08SchemaInvite(['kind' => 'caregiver', 'person_id' => $child->person_id, 'scopes' => '{bookings,act_for,recordings}']));
        schemaAccepts(fn () => wp08SchemaInvite(['kind' => 'own_account', 'family_group_id' => $family['group']->id,
            'person_id' => $child->person_id, 'invite_code_hash' => null]));
    });

    it('keeps one pending family invitation per phone and group, and every closed status lets a new one in', function (): void {
        $family = wp08SchemaFamily();
        $phone = wp08SchemaHex();
        $open = wp08SchemaInvite(['family_group_id' => $family['group']->id, 'phone_hash' => $phone]);

        schemaRefuses(fn () => wp08SchemaInvite(['family_group_id' => $family['group']->id, 'phone_hash' => $phone]), 'account_invitations_open_unique');
        schemaAccepts(fn () => wp08SchemaInvite(['family_group_id' => wp08SchemaFamily()['group']->id, 'phone_hash' => $phone]));

        $accepter = User::factory()->create()->id;
        foreach (['accepted', 'declined', 'cancelled', 'expired', 'void'] as $status) {
            DB::update('UPDATE account_invitations SET status = ?, responded_at = now(), accepted_user_id = ? WHERE id = ?',
                [$status, $status === 'accepted' ? $accepter : null, $open]);
            $open = wp08SchemaInvite(['family_group_id' => $family['group']->id, 'phone_hash' => $phone]);
        }
        expect(DB::table('account_invitations')->where('family_group_id', $family['group']->id)->where('status', 'pending')->count())->toBe(1);
    });

    it('keeps one pending caregiver invitation per phone and person', function (): void {
        $person = Person::factory()->create();
        $phone = wp08SchemaHex();
        wp08SchemaInvite(['kind' => 'caregiver', 'person_id' => $person->id, 'scopes' => '{bookings}', 'phone_hash' => $phone]);

        schemaRefuses(fn () => wp08SchemaInvite(['kind' => 'caregiver', 'person_id' => $person->id, 'scopes' => '{consults}', 'phone_hash' => $phone]), 'account_invitations_open_unique');
        schemaAccepts(fn () => wp08SchemaInvite(['kind' => 'caregiver', 'person_id' => Person::factory()->create()->id, 'scopes' => '{bookings}', 'phone_hash' => $phone]));
    });

    it('refuses an own-account invitation for a dependant that has one pending, whatever the phone', function (): void {
        $family = wp08SchemaFamily();
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);
        $move = ['kind' => 'own_account', 'family_group_id' => $family['group']->id, 'person_id' => $child->person_id, 'invite_code_hash' => null];
        $first = wp08SchemaInvite($move);

        schemaRefuses(fn () => wp08SchemaInvite($move), 'account_invitations_own_account_unique');

        DB::update("UPDATE account_invitations SET status = 'cancelled' WHERE id = ?", [$first]);
        schemaAccepts(fn () => wp08SchemaInvite($move));
    });
});

describe('WP-08 family guards (decision 12)', function (): void {
    it('refuses deleting a group that has member rows (the FK is RESTRICT now)', function (): void {
        $family = wp08SchemaFamily();

        schemaRefuses(fn () => DB::table('family_groups')->where('id', $family['group']->id)->delete(), 'family_members_family_group_id_foreign');
    });

    it('freezes member roles except the holder and adult swap', function (): void {
        $family = wp08SchemaFamily();
        $adult = FamilyMember::factory()->adult()->create(['family_group_id' => $family['group']->id]);
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);

        schemaRefuses(fn () => $child->update(['member_role' => 'adult', 'can_manage_dependants' => true]), 'family_members_role_guard');
        schemaRefuses(fn () => DB::table('family_members')->where('id', $adult->id)->update(['member_role' => 'dependant', 'can_manage_dependants' => false]), 'family_members_role_guard');
        schemaAccepts(function () use ($family, $adult): void {
            DB::table('family_members')->where('id', $family['holder']->id)->update(['member_role' => 'adult']);
            DB::table('family_members')->where('id', $adult->id)->update(['member_role' => 'holder']);
            DB::table('family_groups')->where('id', $family['group']->id)->update(['holder_member_id' => $adult->id]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
    });

    it('never moves a member row to another group or another person', function (): void {
        $family = wp08SchemaFamily();
        $adult = FamilyMember::factory()->adult()->create(['family_group_id' => $family['group']->id]);
        $elsewhere = wp08SchemaFamily()['group'];

        schemaRefuses(fn () => DB::table('family_members')->where('id', $adult->id)->update(['family_group_id' => $elsewhere->id]), 'family_members_no_move');
        schemaRefuses(fn () => DB::table('family_members')->where('id', $adult->id)->update(['person_id' => Person::factory()->create()->id]), 'family_members_no_move');
    });

    it('gives a holder or adult a login and a dependant none', function (): void {
        $family = wp08SchemaFamily();

        schemaRefuses(fn () => FamilyMember::factory()->adult()->create([
            'family_group_id' => $family['group']->id, 'person_id' => Person::factory()->dependant()->create()->id,
        ]), 'family_members_login_rule');
        schemaRefuses(fn () => FamilyMember::factory()->dependant()->create([
            'family_group_id' => $family['group']->id, 'person_id' => Person::factory()->create()->id,
        ]), 'family_members_login_rule');
    });

    it('keeps one live holder per group and one held group per person', function (): void {
        $family = wp08SchemaFamily();
        $second = wp08SchemaFamily();

        schemaRefuses(fn () => FamilyMember::factory()->holder()->create(['family_group_id' => $family['group']->id]), 'family_members_one_holder');
        schemaRefuses(fn () => FamilyMember::factory()->holder()->create([
            'family_group_id' => FamilyGroup::factory()->create()->id, 'person_id' => $second['holder']->person_id,
        ]), 'family_members_one_held_group');
    });

    it('needs a holder member row for every group', function (): void {
        $user = User::factory()->create()->id;

        schemaRefuses(fn () => DB::insert("INSERT INTO family_groups (name, holder_user_id, max_members_snapshot) VALUES ('No holder', ?, 6)", [$user]), 'holder_member_id');
    });

    it('derives holder_user_id from the holder row and refuses setting it by hand', function (): void {
        $family = wp08SchemaFamily();
        $login = Person::query()->whereKey($family['holder']->person_id)->value('user_id');

        expect(DB::table('family_groups')->where('id', $family['group']->id)->value('holder_user_id'))->toBe($login);
        schemaRefuses(fn () => DB::table('family_groups')->where('id', $family['group']->id)
            ->update(['holder_user_id' => User::factory()->create()->id]), 'family_groups_holder_user_guard');
    });

    it('moves holder_user_id with a hand-over', function (): void {
        $family = wp08SchemaFamily();
        $adult = FamilyMember::factory()->adult()->create(['family_group_id' => $family['group']->id]);

        DB::table('family_members')->where('id', $family['holder']->id)->update(['member_role' => 'adult']);
        DB::table('family_members')->where('id', $adult->id)->update(['member_role' => 'holder']);
        DB::table('family_groups')->where('id', $family['group']->id)->update(['holder_member_id' => $adult->id]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        expect(DB::table('family_groups')->where('id', $family['group']->id)->value('holder_user_id'))
            ->toBe(Person::query()->whereKey($adult->person_id)->value('user_id'));
    });

    it('refuses at commit a group that points at a member row that is no longer its holder', function (): void {
        $family = wp08SchemaFamily();
        $adult = FamilyMember::factory()->adult()->create(['family_group_id' => $family['group']->id]);

        schemaRefuses(function () use ($family): void {
            DB::table('family_members')->where('id', $family['holder']->id)->update(['member_role' => 'adult']);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }, 'family_groups_holder_check');
        schemaRefuses(function () use ($family, $adult): void {
            DB::table('family_groups')->where('id', $family['group']->id)->update(['holder_member_id' => $adult->id]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }, 'family_groups_holder_check');
    });

    it('refuses at commit a holder pointer into another group', function (): void {
        $family = wp08SchemaFamily();
        $other = wp08SchemaFamily();

        schemaRefuses(function () use ($family, $other): void {
            DB::statement('UPDATE family_groups SET holder_member_id = ? WHERE id = ?', [$other['holder']->id, $family['group']->id]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }, 'family_groups_holder_member_foreign');
    });

    it('refuses changing the login of a live holder or adult', function (): void {
        $family = wp08SchemaFamily();
        $adult = FamilyMember::factory()->adult()->create(['family_group_id' => $family['group']->id]);

        schemaRefuses(fn () => DB::table('persons')->where('id', $family['holder']->person_id)->update(['user_id' => User::factory()->create()->id]), 'persons_family_login_guard');
        schemaRefuses(fn () => DB::table('persons')->where('id', $adult->person_id)->update(['user_id' => User::factory()->create()->id]), 'persons_family_login_guard');
    });

    it('lets an active dependant get a login only when the same transaction ends the dependant row', function (): void {
        $family = wp08SchemaFamily();
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);
        $login = User::factory()->create()->id;

        schemaRefuses(function () use ($child, $login): void {
            DB::table('persons')->where('id', $child->person_id)->update(['user_id' => $login]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }, 'persons_dependant_login_check');
        schemaAccepts(function () use ($child, $login): void {
            DB::table('family_members')->where('id', $child->id)->update(['left_at' => now()]);
            DB::table('persons')->where('id', $child->person_id)->update(['user_id' => $login]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
    });
});

describe('WP-08 member limit (decision 12)', function (): void {
    it('refuses a member past max_members_snapshot', function (): void {
        $family = wp08SchemaFamily(3);
        FamilyMember::factory()->adult()->create(['family_group_id' => $family['group']->id]);
        FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);

        schemaRefuses(fn () => FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]), 'family member limit');
    });

    it('counts live pending family_adult invitations, not expired, own_account or caregiver ones', function (): void {
        $family = wp08SchemaFamily(3);
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);
        wp08SchemaInvite(['family_group_id' => $family['group']->id, 'expires_at' => '-1 hour']);
        wp08SchemaInvite(['kind' => 'own_account', 'family_group_id' => $family['group']->id, 'person_id' => $child->person_id, 'invite_code_hash' => null]);
        wp08SchemaInvite(['kind' => 'caregiver', 'person_id' => $child->person_id, 'scopes' => '{bookings}']);
        wp08SchemaInvite(['family_group_id' => $family['group']->id]);

        schemaRefuses(fn () => FamilyMember::factory()->adult()->create(['family_group_id' => $family['group']->id]), 'family member limit');
        schemaRefuses(fn () => wp08SchemaInvite(['family_group_id' => $family['group']->id]), 'family member limit');
    });

    it('lets an accept in at exactly full: the invitation is marked accepted before the member row', function (): void {
        $family = wp08SchemaFamily(3);
        FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);
        $invitation = wp08SchemaInvite(['family_group_id' => $family['group']->id]);
        $invitee = Person::factory()->create();

        schemaAccepts(function () use ($family, $invitation, $invitee): void {
            DB::update("UPDATE account_invitations SET status = 'accepted', responded_at = now(), accepted_user_id = ? WHERE id = ?", [$invitee->user_id, $invitation]);
            FamilyMember::factory()->adult()->create(['family_group_id' => $family['group']->id, 'person_id' => $invitee->id]);
        });
    });

    it('never refuses a leave, even in an over-full group, and refuses a restore into a full one', function (): void {
        $family = wp08SchemaFamily();
        $adult = FamilyMember::factory()->adult()->create(['family_group_id' => $family['group']->id]);
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);
        DB::table('family_groups')->where('id', $family['group']->id)->update(['max_members_snapshot' => 1]);

        schemaAccepts(fn () => DB::table('family_members')->where('id', $adult->id)->update(['left_at' => now()]));
        schemaAccepts(fn () => DB::table('family_members')->where('id', $child->id)->update(['left_at' => now()]));
        schemaRefuses(fn () => DB::table('family_members')->where('id', $child->id)->update(['left_at' => null]), 'family member limit');
    });
});

describe('WP-08 the row version of persons (decision 8)', function (): void {
    it('guards persons with zz_row_version, and no BEFORE UPDATE trigger of persons sorts after it', function (): void {
        $after = DB::table(DB::raw('pg_trigger'))->whereRaw("tgrelid = 'persons'::regclass AND NOT tgisinternal
            AND (tgtype & 2) = 2 AND (tgtype & 16) = 16 AND tgname > ?", [RowVersion::TRIGGER])->orderBy('tgname')->pluck('tgname')->all();

        expect(RowVersion::guards('persons'))->toBeTrue()
            ->and($after)->toBe([]);
    });

    it('moves the version on a write that never calls touch(), and not on the no-op lock', function (): void {
        $person = Person::factory()->create();
        $first = ETag::of('persons', $person->id);

        DB::statement('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$person->id]);
        expect(ETag::of('persons', $person->id))->toBe($first);

        DB::table('persons')->where('id', $person->id)->update(['display_name' => 'Another Name']);
        expect(ETag::of('persons', $person->id))->not->toBe($first);
    });

    it('lets the no-op lock of a person row pass every new guard, a live holder and a dependant included', function (): void {
        $family = wp08SchemaFamily();
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $family['group']->id]);
        $before = [ETag::of('persons', $family['holder']->person_id), ETag::of('persons', $child->person_id)];

        schemaAccepts(function () use ($family, $child): void {
            DB::statement('UPDATE persons SET updated_at = updated_at WHERE id IN (?, ?)', [$family['holder']->person_id, $child->person_id]);
            DB::statement('UPDATE family_groups SET updated_at = updated_at WHERE id = ?', [$family['group']->id]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
        expect([ETag::of('persons', $family['holder']->person_id), ETag::of('persons', $child->person_id)])->toBe($before);
    });
});

describe('WP-08 caregiver link window (decisions 21, 22)', function (): void {
    it('refuses a link outside its window rules, one CHECK each', function (array $row, string $constraint): void {
        schemaRefuses(fn () => CaregiverLink::factory()->create($row), $constraint);
    })->with([
        'active not accepted' => [['status' => 'active', 'invite_code_hash' => null, 'accepted_at' => null], 'caregiver_links_active_accepted_check'],
        'revoked without the time' => [['status' => 'revoked', 'accepted_at' => '2026-12-01 10:00:00+00'], 'caregiver_links_revoked_check'],
        'ends before it starts' => [['status' => 'active', 'accepted_at' => '2026-12-01 10:00:00+00', 'valid_until' => '2026-12-01 09:00:00+00'], 'caregiver_links_window_check'],
    ]);

    it('accepts an active link with an end date after its acceptance and who ended it', function (): void {
        schemaAccepts(fn () => CaregiverLink::factory()->create(['status' => 'revoked', 'accepted_at' => '2026-12-01 10:00:00+00',
            'valid_until' => '2026-12-31 10:00:00+00', 'revoked_at' => '2026-12-02 10:00:00+00', 'ended_by' => User::factory()->create()->id]));
    });
});

describe('WP-08 access grant sources (decisions 17, 21)', function (): void {
    it('refuses grants against the source rules, one CHECK each', function (array $row, string $constraint): void {
        $link = CaregiverLink::factory()->create(['status' => 'active', 'accepted_at' => now()]);
        $row = array_map(fn (mixed $value): mixed => match ($value) {
            ':link' => $link->id, ':later' => now()->addDays(7), default => $value
        }, $row);

        schemaRefuses(fn () => AccessGrant::factory()->create($row), $constraint);
    })->with([
        'source' => [['source' => 'gift'], 'access_grants_source_check'],
        'caregiver grant without its link' => [['source' => 'caregiver_link'], 'access_grants_caregiver_link_check'],
        'family share naming a link' => [['source' => 'family_share', 'caregiver_link_id' => ':link'], 'access_grants_caregiver_link_check'],
        'doctor share to a user' => [['source' => 'doctor_share', 'valid_until' => ':later'], 'access_grants_doctor_share_check'],
        'doctor grantee as a family share' => [['grantee_type' => 'doctor', 'grantee_id' => '019b1000-0000-7000-8000-0000000000bb', 'source' => 'family_share', 'valid_until' => ':later'], 'access_grants_doctor_share_check'],
    ]);

    it('accepts the recordings scope and a caregiver grant that names its link', function (): void {
        $link = CaregiverLink::factory()->create(['status' => 'active', 'accepted_at' => now()]);

        schemaAccepts(fn () => AccessGrant::factory()->create(['source' => 'caregiver_link', 'caregiver_link_id' => $link->id, 'scope' => 'recordings']));
    });

    it('keeps one live row per person, grantee, source, scope and item', function (): void {
        $link = CaregiverLink::factory()->create(['status' => 'active', 'accepted_at' => now()]);
        $grant = AccessGrant::factory()->create(['source' => 'family_share', 'scope' => 'bookings']);
        $same = ['person_id' => $grant->person_id, 'grantee_id' => $grant->grantee_id, 'scope' => 'bookings'];

        schemaRefuses(fn () => AccessGrant::factory()->create($same + ['source' => 'family_share']), 'access_grants_live_scope_unique');
        schemaAccepts(fn () => AccessGrant::factory()->create($same + ['source' => 'caregiver_link', 'caregiver_link_id' => $link->id]));

        $grant->update(['revoked_at' => now()]);
        schemaAccepts(fn () => AccessGrant::factory()->create($same + ['source' => 'family_share']));
    });
});

describe('WP-08 users.ui_chosen (decision 10)', function (): void {
    it('starts empty and holds only the four field names', function (): void {
        $user = User::factory()->create();

        expect(DB::selectOne('SELECT cardinality(ui_chosen) AS n FROM users WHERE id = ?', [$user->id])->n)->toBe(0);
        schemaRefuses(fn () => DB::statement("UPDATE users SET ui_chosen = '{locale,colour}' WHERE id = ?", [$user->id]), 'users_ui_chosen_check');
        schemaAccepts(fn () => DB::statement("UPDATE users SET ui_chosen = '{locale,digits,low_data_mode,large_text}' WHERE id = ?", [$user->id]));
    });
});

describe('WP-08 consent guards (decisions 25, 27)', function (): void {
    it('keeps one published version per key and language, and drafts and retired texts beside it', function (): void {
        ConsentDocument::factory()->create(['key' => 'wp08_key', 'version' => 1, 'signup_tick' => null, 'status' => 'published', 'published_at' => now()]);

        schemaRefuses(fn () => ConsentDocument::factory()->create(['key' => 'wp08_key', 'version' => 2, 'signup_tick' => null,
            'status' => 'published', 'published_at' => now()]), 'consent_documents_published_key_unique');
        schemaAccepts(fn () => ConsentDocument::factory()->create(['key' => 'wp08_key', 'version' => 2, 'signup_tick' => null, 'locale' => 'en',
            'status' => 'published', 'published_at' => now()]));
        schemaAccepts(fn () => ConsentDocument::factory()->create(['key' => 'wp08_key', 'version' => 3, 'signup_tick' => null, 'status' => 'draft']));
    });

    it('keeps one published key under each sign-up tick and language', function (): void {
        ConsentDocument::factory()->create(['key' => 'wp08_tick_one', 'version' => 1, 'signup_tick' => 1, 'status' => 'published', 'published_at' => now()]);

        schemaRefuses(fn () => ConsentDocument::factory()->create(['key' => 'wp08_tick_other', 'version' => 1, 'signup_tick' => 1,
            'status' => 'published', 'published_at' => now()]), 'consent_documents_published_tick_unique');
        schemaAccepts(fn () => ConsentDocument::factory()->create(['key' => 'wp08_tick_two', 'version' => 1, 'signup_tick' => 2,
            'is_required' => false, 'status' => 'published', 'published_at' => now()]));
    });

    it('refuses a new version that changes the audience, the tick or the required flag, or drops a purpose', function (array $row): void {
        ConsentDocument::factory()->create(['key' => 'wp08_versioned', 'version' => 1, 'signup_tick' => 1, 'status' => 'published',
            'published_at' => now(), 'purposes' => ['terms', 'privacy', 'ai_listening']]);

        schemaRefuses(fn () => ConsentDocument::factory()->create($row + ['key' => 'wp08_versioned', 'version' => 2, 'signup_tick' => 1,
            'purposes' => ['terms', 'privacy', 'ai_listening']]), 'consent_documents_version_guard');
    })->with([
        'audience' => [['audience' => 'doctor']],
        'tick' => [['signup_tick' => 2]],
        'required flag' => [['is_required' => false]],
        'ai_listening dropped' => [['purposes' => ['terms', 'privacy']]],
    ]);

    it('lets a new version gain a purpose, and refuses a draft edit that drops one', function (): void {
        ConsentDocument::factory()->create(['key' => 'wp08_growing', 'version' => 1, 'signup_tick' => null, 'status' => 'published',
            'published_at' => now(), 'purposes' => ['terms', 'ai_listening']]);
        $draft = ConsentDocument::factory()->create(['key' => 'wp08_growing', 'version' => 2, 'signup_tick' => null, 'purposes' => ['terms', 'ai_listening', 'offers']]);

        schemaRefuses(fn () => $draft->update(['purposes' => ['terms']]), 'consent_documents_version_guard');
    });

    it('accepts the consent contexts family and dependant', function (string $context): void {
        $document = ConsentDocument::factory()->create(['status' => 'published', 'published_at' => now(), 'key' => 'wp08_ctx_'.$context, 'signup_tick' => null]);

        schemaAccepts(fn () => ConsentRecord::factory()->create(['consent_document_id' => $document->id, 'context' => $context]));
    })->with(['family', 'dependant']);
});

describe('WP-08 data rights guards (decisions 29, 30)', function (): void {
    it('allows only the request life of decision 29', function (string $from, string $to, bool $allowed): void {
        $request = DataRightsRequest::factory()->create(['type' => 'correction', 'status' => $from]);
        $write = fn () => DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => $to]);

        $allowed ? schemaAccepts($write) : schemaRefuses($write, 'data_rights_requests_transition_guard');
    })->with([
        ['received', 'in_progress', true], ['received', 'cancelled', true], ['received', 'done', false], ['received', 'waiting_patient', false],
        ['in_progress', 'waiting_patient', true], ['in_progress', 'done', true], ['in_progress', 'refused', true], ['in_progress', 'cancelled', true],
        ['in_progress', 'received', false], ['waiting_patient', 'in_progress', true], ['waiting_patient', 'cancelled', true],
        ['waiting_patient', 'done', false], ['done', 'in_progress', false], ['refused', 'cancelled', false], ['cancelled', 'received', false],
    ]);

    it('sets closed_at on entering a closed status and freezes a closed request, except clearing its details', function (): void {
        $request = DataRightsRequest::factory()->create(['type' => 'correction', 'status' => 'received', 'details_enc' => 'secret text']);
        DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => 'cancelled']);

        expect(DB::table('data_rights_requests')->where('id', $request->id)->value('closed_at'))->not->toBeNull();
        schemaRefuses(fn () => DB::table('data_rights_requests')->where('id', $request->id)->update(['outcome_enc' => 'later']), 'data_rights_requests_transition_guard');
        schemaRefuses(fn () => DB::table('data_rights_requests')->where('id', $request->id)->update(['details_enc' => 'other text']), 'data_rights_requests_transition_guard');
        schemaAccepts(fn () => DB::table('data_rights_requests')->where('id', $request->id)->update(['details_enc' => null]));
    });

    it('refuses an unknown origin and defaults to request', function (): void {
        $request = DataRightsRequest::factory()->create();

        expect(DB::table('data_rights_requests')->where('id', $request->id)->value('origin'))->toBe('request');
        schemaRefuses(fn () => DataRightsRequest::factory()->create(['origin' => 'robot']), 'data_rights_requests_origin_check');
    });

    it('keeps one open export and one open deletion per person, in every open status, and never limits corrections', function (string $type, string $status): void {
        $person = Person::factory()->create();
        DataRightsRequest::factory()->create(['person_id' => $person->id, 'type' => $type, 'status' => $status]);

        schemaRefuses(fn () => DataRightsRequest::factory()->create(['person_id' => $person->id, 'type' => $type]), 'data_rights_requests_open_unique');
        schemaAccepts(fn () => DataRightsRequest::factory()->create(['person_id' => $person->id, 'type' => 'correction']));
        schemaAccepts(fn () => DataRightsRequest::factory()->create(['person_id' => $person->id, 'type' => 'correction']));
    })->with(['export', 'deletion'])->with(['received', 'in_progress', 'waiting_patient']);

    it('lets a new request in once the open one is closed', function (string $closed): void {
        $person = Person::factory()->create();
        DataRightsRequest::factory()->create(['person_id' => $person->id, 'type' => 'deletion', 'status' => $closed]);

        schemaAccepts(fn () => DataRightsRequest::factory()->create(['person_id' => $person->id, 'type' => 'deletion']));
    })->with(['done', 'refused', 'cancelled']);

    it('counts export downloads from zero and never below it', function (): void {
        $job = ExportJob::factory()->create();

        expect(DB::table('export_jobs')->where('id', $job->id)->value('download_count'))->toBe(0);
        schemaRefuses(fn () => DB::table('export_jobs')->where('id', $job->id)->update(['download_count' => -1]), 'export_jobs_download_count_check');
    });
});

describe('WP-08 legal holds (decision 34)', function (): void {
    it('refuses holds against their rules, one CHECK each', function (string $sql, array $bind, string $constraint): void {
        $ids = ['person' => Person::factory()->create()->id, 'user' => User::factory()->create()->id, 'consult' => Consult::factory()->create()->id];

        schemaRefuses(fn () => DB::insert($sql, array_map(fn (string $key): string => $ids[$key], $bind)), $constraint);
    })->with([
        'both subjects' => ["INSERT INTO legal_holds (person_id, consult_id, reason, placed_by) VALUES (?, ?, 'Court order 2026 number 12345', ?)", ['person', 'consult', 'user'], 'legal_holds_subject_check'],
        'no subject' => ["INSERT INTO legal_holds (reason, placed_by) VALUES ('Court order 2026 number 12345', ?)", ['user'], 'legal_holds_subject_check'],
        'short reason' => ["INSERT INTO legal_holds (person_id, reason, placed_by) VALUES (?, 'Too short a reason', ?)", ['person', 'user'], 'legal_holds_reason_check'],
        'released by nobody' => ["INSERT INTO legal_holds (person_id, reason, placed_by, released_at, release_reason) VALUES (?, 'Court order 2026 number 12345', ?, now(), 'Order lifted')", ['person', 'user'], 'legal_holds_released_by_check'],
        'released for no reason' => ["INSERT INTO legal_holds (person_id, reason, placed_by, released_at, released_by) VALUES (?, 'Court order 2026 number 12345', ?, now(), ?)", ['person', 'user', 'user'], 'legal_holds_release_reason_check'],
    ]);

    it('is released once and otherwise never changed or deleted', function (): void {
        $person = Person::factory()->create()->id;
        $user = User::factory()->create()->id;
        $hold = (string) DB::selectOne("INSERT INTO legal_holds (person_id, reason, placed_by) VALUES (?, 'Court order 2026 number 12345', ?) RETURNING id", [$person, $user])->id;

        schemaRefuses(fn () => DB::update("UPDATE legal_holds SET reason = 'A different reason of some length' WHERE id = ?", [$hold]), 'legal_holds_release_once');
        schemaRefuses(fn () => DB::delete('DELETE FROM legal_holds WHERE id = ?', [$hold]), 'legal_holds_release_once');
        schemaAccepts(fn () => DB::update("UPDATE legal_holds SET released_at = now(), released_by = ?, release_reason = 'Order lifted' WHERE id = ?", [$user, $hold]));
        schemaRefuses(fn () => DB::update("UPDATE legal_holds SET release_reason = 'Changed my mind' WHERE id = ?", [$hold]), 'legal_holds_release_once');
    });

    it('accepts a consult hold, and a hold leaves the person row version as it was', function (): void {
        $consult = Consult::factory()->create();
        $before = ETag::of('persons', $consult->person_id);

        schemaAccepts(fn () => DB::insert("INSERT INTO legal_holds (consult_id, reason, placed_by) VALUES (?, 'Court order 2026 number 12345', ?)",
            [$consult->id, User::factory()->create()->id]));
        expect(ETag::of('persons', $consult->person_id))->toBe($before);
    });
});

describe('WP-08 phone move support (decision 37)', function (): void {
    it('needs both match results on a support move', function (): void {
        schemaRefuses(fn () => PhoneChangeRequest::factory()->create(['method' => 'support_check', 'name_matched' => true]), 'phone_change_requests_support_match_check');
    });

    it('refuses a completed support move without two different people, and one straight from pending', function (): void {
        $checker = User::factory()->create()->id;
        $approver = User::factory()->create()->id;
        $move = fn (string $status, ?string $checkedBy = null): PhoneChangeRequest => PhoneChangeRequest::factory()->create([
            'method' => 'support_check', 'status' => $status, 'name_matched' => true, 'birth_date_matched' => true, 'wait_hours' => 24, 'checked_by' => $checkedBy,
        ] + MoveFixtures::facts());

        $noChecker = $move('verified');
        schemaRefuses(fn () => DB::update("UPDATE phone_change_requests SET status = 'completed', approved_by = ? WHERE id = ?", [$approver, $noChecker->id]), 'phone_change_requests_two_person_check');
        $twice = $move('verified', $checker);
        schemaRefuses(fn () => DB::update("UPDATE phone_change_requests SET status = 'completed', approved_by = ? WHERE id = ?", [$checker, $twice->id]), 'phone_change_requests_two_person_check');
        $pending = $move('pending', $checker);
        schemaRefuses(fn () => DB::update("UPDATE phone_change_requests SET status = 'completed', approved_by = ? WHERE id = ?", [$approver, $pending->id]), 'phone_change_requests_support_transition');
        schemaAccepts(fn () => DB::update("UPDATE phone_change_requests SET status = 'completed', approved_by = ?, approved_at = now() WHERE id = ?", [$approver, $twice->id]));
    });

    it('takes a checked or completed support move only with both calls: the face matched, and the old number asked (RW8D2, H-3)', function (string $status): void {
        $move = PhoneChangeRequest::factory()->support()->create(['checked_by' => User::factory()->create()->id, 'approved_by' => User::factory()->create()->id, 'checked_at' => now()]);
        $to = fn (string $facts) => fn () => DB::update("UPDATE phone_change_requests SET status = 'verified', {$facts} WHERE id = ?", [$move->id]);

        foreach ([
            'face_matched = true, old_number_answer = \'knows\', checked_at = NULL', 'face_matched = NULL, old_number_answer = NULL', "face_matched = NULL, old_number_answer = 'knows'", "face_matched = false, old_number_answer = 'knows'",
            'face_matched = true, old_number_answer = NULL', "face_matched = true, old_number_answer = 'does_not_know'",
        ] as $facts) {
            schemaRefuses($to($facts), 'phone_change_requests_calls_check');
        }
        schemaRefuses(fn () => DB::update("UPDATE phone_change_requests SET old_number_answer = 'maybe' WHERE id = ?", [$move->id]), 'phone_change_requests_old_number_answer_check');
        schemaAccepts($to("face_matched = true, old_number_answer = 'no_answer'"));
        if ($status === 'completed') {
            schemaRefuses(fn () => DB::update("UPDATE phone_change_requests SET status = 'completed', face_matched = NULL WHERE id = ?", [$move->id]), 'phone_change_requests_calls_check');
        }
        // A move with both codes has no such calls.
        schemaAccepts(fn () => PhoneChangeRequest::factory()->create(['status' => 'verified']));
    })->with(['verified', 'completed']);

    it('counts tries from one, and claims never below zero (RW8D2, M-4 and L-1)', function (): void {
        $move = PhoneChangeRequest::factory()->support()->create();
        expect(DB::table('phone_change_requests')->where('id', $move->id)->first(['tries', 'other_claims', 'other_accounts']))->toEqual((object) ['tries' => 1, 'other_claims' => 0, 'other_accounts' => 0]);

        foreach (['tries = 0', 'other_claims = -1', 'other_accounts = -1'] as $set) {
            schemaRefuses(fn () => DB::update("UPDATE phone_change_requests SET {$set} WHERE id = ?", [$move->id]), 'phone_change_requests_counts_check');
        }
        foreach (['tries', 'other_claims', 'other_accounts'] as $column) {
            schemaRefuses(fn () => DB::update("UPDATE phone_change_requests SET {$column} = NULL WHERE id = ?", [$move->id]), '"'.$column.'"');
        }
    });

    it('keeps the number that may get an account back on a locked account only, as a hash of 32 bytes (RW8D2, H-1)', function (): void {
        $user = User::factory()->create(['status' => 'locked']);
        $hash = str_repeat('ab', 32);

        schemaRefuses(fn () => DB::update("UPDATE users SET frozen_phone_hash = decode('abcd', 'hex') WHERE id = ?", [$user->id]), 'users_frozen_phone_hash_check');
        schemaAccepts(fn () => DB::update("UPDATE users SET frozen_phone_hash = decode('{$hash}', 'hex') WHERE id = ?", [$user->id]));
        DB::update("UPDATE users SET frozen_phone_hash = decode('{$hash}', 'hex') WHERE id = ?", [$user->id]);
        foreach (['active', 'closed'] as $status) {
            schemaRefuses(fn () => DB::update('UPDATE users SET status = ? WHERE id = ?', [$status, $user->id]), 'users_frozen_phone_locked_check');
        }
        schemaAccepts(fn () => DB::update("UPDATE users SET status = 'active', frozen_phone_hash = NULL WHERE id = ?", [$user->id]));
        expect(DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'users_frozen_phone_hash_index'"))->toContain('WHERE (frozen_phone_hash IS NOT NULL)');
    });

    it('takes a way back only as a support move to another number, and lets its check stand on any answer (RW8D2, H-1)', function (): void {
        $move = PhoneChangeRequest::factory()->support()->create(['checked_by' => User::factory()->create()->id] + MoveFixtures::facts());
        expect($move->refresh()->returns)->toBeFalse();
        schemaRefuses(fn () => DB::update('UPDATE phone_change_requests SET returns = NULL WHERE id = ?', [$move->id]), '"returns"');
        schemaRefuses(fn () => DB::update('UPDATE phone_change_requests SET returns = true, new_phone_hash = old_phone_hash WHERE id = ?', [$move->id]), 'phone_change_requests_new_phone_check');
        $codes = PhoneChangeRequest::factory()->create();
        schemaRefuses(fn () => DB::update('UPDATE phone_change_requests SET returns = true WHERE id = ?', [$codes->id]), 'phone_change_requests_returns_check');

        $verify = "UPDATE phone_change_requests SET status = 'verified', old_number_answer = 'does_not_know'";
        schemaRefuses(fn () => DB::update("{$verify} WHERE id = ?", [$move->id]), 'phone_change_requests_calls_check');
        schemaAccepts(fn () => DB::update("{$verify}, returns = true WHERE id = ?", [$move->id]));
        schemaRefuses(fn () => DB::update("UPDATE phone_change_requests SET status = 'verified', returns = true, old_number_answer = NULL WHERE id = ?", [$move->id]), 'phone_change_requests_calls_check');
    });

    it('keeps the wait on the row of every support move, 0 to 72 hours (RW8D2, L-6)', function (): void {
        $move = PhoneChangeRequest::factory()->support()->create();
        foreach (['NULL', '-1', '73'] as $hours) {
            schemaRefuses(fn () => DB::update("UPDATE phone_change_requests SET wait_hours = {$hours} WHERE id = ?", [$move->id]), 'phone_change_requests_wait_hours_check');
        }
        schemaAccepts(fn () => DB::update('UPDATE phone_change_requests SET wait_hours = 0 WHERE id = ?', [$move->id]));
        schemaAccepts(fn () => DB::update('UPDATE phone_change_requests SET wait_hours = 72 WHERE id = ?', [$move->id]));
        // A move with both codes waits for nobody.
        expect(PhoneChangeRequest::factory()->create()->refresh()->wait_hours)->toBeNull();
    });

    it('keeps one open support move per user and per new number, pending and verified alike', function (string $status): void {
        $first = PhoneChangeRequest::factory()->create(['method' => 'support_check', 'status' => $status, 'name_matched' => true, 'birth_date_matched' => false, 'wait_hours' => 24] + MoveFixtures::facts());
        $row = ['method' => 'support_check', 'name_matched' => false, 'birth_date_matched' => false, 'wait_hours' => 24];

        schemaRefuses(fn () => PhoneChangeRequest::factory()->create($row + ['user_id' => $first->user_id]), 'phone_change_requests_support_user_unique');
        schemaRefuses(fn () => PhoneChangeRequest::factory()->create($row + ['new_phone_hash' => $first->new_phone_hash]), 'phone_change_requests_support_new_phone_unique');

        DB::update("UPDATE phone_change_requests SET status = 'rejected' WHERE id = ?", [$first->id]);
        schemaAccepts(fn () => PhoneChangeRequest::factory()->create($row + ['user_id' => $first->user_id, 'new_phone_hash' => $first->new_phone_hash]));
    })->with(['pending', 'verified']);

    it('keeps evidence of a known kind, one row per file, with or without a request', function (): void {
        $file = (string) DB::selectOne("INSERT INTO files (bucket, object_key, mime, size_bytes, sha256, encryption)
            SELECT 'vault', 'identity-evidence/x/' || gen_random_uuid(), 'image/jpeg', 10, decode(repeat('ab', 32), 'hex'), 'bucket'
            RETURNING id")->id;

        schemaRefuses(fn () => DB::insert("INSERT INTO phone_change_evidence (file_id, kind) VALUES (?, 'selfie')", [$file]), 'phone_change_evidence_kind_check');
        schemaAccepts(fn () => DB::insert("INSERT INTO phone_change_evidence (file_id, kind) VALUES (?, 'nid_photo')", [$file]));
        schemaRefuses(fn () => DB::insert("INSERT INTO phone_change_evidence (file_id, kind) VALUES (?, 'birth_certificate')", [$file]), 'phone_change_evidence_file_id_unique');
    });

    it('ties ticket kinds to a user: phone_move never has one, phone_change always has one', function (): void {
        $user = User::factory()->create()->id;
        $ticket = "INSERT INTO auth_tickets (ticket_hash, kind, phone_hash, user_id, account_kind, surface, expires_at)
            VALUES (decode(?, 'hex'), ?, decode(?, 'hex'), ?, 'patient', 'patient_web', now() + interval '5 minutes')";

        schemaRefuses(fn () => DB::insert($ticket, [wp08SchemaHex(), 'phone_move', wp08SchemaHex(), $user]), 'auth_tickets_user_check');
        schemaRefuses(fn () => DB::insert($ticket, [wp08SchemaHex(), 'phone_change', wp08SchemaHex(), null]), 'auth_tickets_user_check');
        schemaAccepts(fn () => DB::insert($ticket, [wp08SchemaHex(), 'phone_move', wp08SchemaHex(), null]));
        schemaAccepts(fn () => DB::insert($ticket, [wp08SchemaHex(), 'move_objection', wp08SchemaHex(), $user]));
        schemaAccepts(fn () => DB::insert($ticket, [wp08SchemaHex(), 'freeze', wp08SchemaHex(), $user]));
    });

    it('keeps the ten code purposes of main and adds phone_move_new', function (string $purpose): void {
        // The code of a health worker names who asked (plan-WP-24 decision 22).
        $asker = in_array($purpose, ['assist_session', 'consent_proof'], true) ? User::factory()->kind('staff')->create()->id : null;
        schemaAccepts(fn () => DB::insert("INSERT INTO otp_codes (phone_hash, purpose, code_hash, expires_at, audience, asked_by_user_id)
            VALUES (decode(?, 'hex'), ?, 'x', now() + interval '5 minutes', 'patient', ?)", [wp08SchemaHex(), $purpose, $asker]));
    })->with(['sign_up', 'sign_in', 'staff_sign_in', 'new_device', 'pin_reset', 'phone_change_old', 'phone_change_new',
        'caregiver_invite', 'consent_proof', 'assist_session', 'phone_move_new']);
});

describe('WP-08 down() restores the main a04e5b0 lists exactly', function (): void {
    it('rebuilds the auth_tickets and otp_codes CHECKs with the main lists', function (): void {
        expect(wp08SchemaCheckValues('auth_tickets_kind_check'))->toBe(['sign_up', 'second_step', 'pin_reset', 'phone_change', 'freeze', 'move_objection', 'phone_move'])
            ->and(wp08SchemaCheckValues('auth_tickets_user_check'))->toBe(['sign_up', 'phone_move']);

        wp08SchemaDown('2026_12_22_003080_add_phone_move_support');

        expect(wp08SchemaCheckValues('auth_tickets_kind_check'))->toBe(['sign_up', 'second_step', 'pin_reset', 'phone_change', 'freeze'])
            ->and(wp08SchemaCheckValues('auth_tickets_user_check'))->toBe(['sign_up'])
            ->and(wp08SchemaCheckValues('otp_codes_purpose_check'))->toBe(['sign_up', 'sign_in', 'staff_sign_in', 'new_device',
                'pin_reset', 'phone_change_old', 'phone_change_new', 'caregiver_invite', 'consent_proof', 'assist_session'])
            ->and(Schema::hasTable('phone_change_evidence'))->toBeFalse();
    });

    it('rebuilds the consent context, request status and grant scope CHECKs with the main lists', function (): void {
        wp08SchemaDown('2026_12_22_003060_add_data_rights_guards');
        wp08SchemaDown('2026_12_22_003050_add_consent_guards');
        wp08SchemaDown('2026_12_22_003030_add_access_grant_guards');

        expect(wp08SchemaCheckValues('data_rights_requests_status_check'))->toBe(['received', 'in_progress', 'waiting_patient', 'done', 'refused'])
            ->and(wp08SchemaCheckValues('consent_records_context_check'))->toBe(['signup', 'reconsent', 'consult', 'pharmacy_send',
                'referral', 'bionic_link', 'caregiver_link', 'settings', 'doctor_onboarding', 'call_invite'])
            ->and(wp08SchemaCheckValues('access_grants_scope_check'))->toBe(['profile', 'bookings', 'consults', 'prescriptions',
                'vault_all', 'vault_item', 'payments', 'act_for', 'consult_on_behalf']);
    });

    it('takes the family guards and the row version of persons away, and puts CASCADE back', function (): void {
        wp08SchemaDown('2026_12_22_003010_add_family_guards');

        expect(RowVersion::guards('persons'))->toBeFalse()
            ->and(Schema::hasColumn('family_groups', 'holder_member_id'))->toBeFalse()
            ->and(DB::selectOne("SELECT confdeltype FROM pg_constraint WHERE conname = 'family_members_family_group_id_foreign'")->confdeltype)->toBe('c');
    });
});
