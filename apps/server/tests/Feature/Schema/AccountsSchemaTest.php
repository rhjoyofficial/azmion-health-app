<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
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
use App\Modules\Foundation\Models\EmergencyAccess;
use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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

    it('lets a whole group go at once (members cascade with it)', function (): void {
        [$group] = accountsMakeFamily();
        schemaAccepts(fn () => DB::table('family_groups')->where('id', $group->id)->delete());
        expect(DB::table('family_members')->where('family_group_id', $group->id)->exists())->toBeFalse();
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
        schemaAccepts(fn () => ConsentRecord::factory()->create(['method' => 'doctor_verbal', 'context' => 'consult', 'recording_offset_ms' => 61_000]));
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
