<?php

declare(strict_types=1);

use App\Core\Database\Casts\Bytea;
use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Prescriptions\Models\FollowUpPlan;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\MedicineImportBatch;
use App\Modules\Prescriptions\Models\MedicineInteraction;
use App\Modules\Prescriptions\Models\MedicineRule;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionShare;
use App\Modules\Prescriptions\Models\PrescriptionTest;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Models\PrescriptionWarning;
use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;
use Database\Factories\Booking\VoiceNoteFactory;
use Database\Factories\Prescriptions\MedicineRuleFactory;
use Database\Factories\Prescriptions\PrescriptionVersionFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RuleSetFixtures;

/*
 * M06 Prescriptions (spec/02 section 7, plan-WP-04 decisions 4, 6, 7, 11, review items R3, R4, R8, R9): what the
 * database itself refuses. A signed version is a medical-legal record. Two-connection races (an item insert racing
 * the signature, a rule entry racing the publish) are written by the lead in ConcurrencyTest.
 */

/** A uuid that matches no row. */
function rxMissingId(): string
{
    return (string) Str::uuid7();
}

/** Sign $version the way the SignAction will, and return it fresh. */
function rxSign(PrescriptionVersion $version): PrescriptionVersion
{
    $version->update(PrescriptionVersionFactory::signature($version));

    return $version->fresh() ?? throw new RuntimeException('version vanished');
}

/** The columns of a new state after the signature; a cancel names its reason, its hour and who did it (plan-WP-17 decision 26). */
function rxTo(string $status, string $reason = 'Wrong patient'): array
{
    return $status !== 'cancelled' ? ['status' => $status]
        : ['status' => $status, 'cancel_reason' => $reason, 'cancelled_at' => CarbonImmutable::now(), 'cancelled_by' => User::factory()->create()->id];
}

/** A draft version with one item, one test and two warnings (one tied to the item). */
function rxDraftWithChildren(): PrescriptionVersion
{
    $version = PrescriptionVersion::factory()->create();
    $item = PrescriptionItem::factory()->create(['version_id' => $version->id]);
    PrescriptionTest::factory()->create(['version_id' => $version->id]);
    PrescriptionWarning::factory()->create(['version_id' => $version->id]);
    PrescriptionWarning::factory()->create(['version_id' => $version->id, 'item_id' => $item->id, 'kind' => 'dose']);

    return $version;
}

/** A signed version 1 and a draft version 2 (an amend in progress) of one prescription. */
function rxSignedAndDraft(): array
{
    $signed = rxSign(rxDraftWithChildren());
    $draft = PrescriptionVersion::factory()->create([
        'prescription_id' => $signed->prescription_id, 'version_no' => 2, 'amend_reason' => 'Dose corrected',
    ]);

    return [$signed, $draft];
}

/** Factories of the three child tables of a version, with a row of each made inside $version. */
function rxChildIn(string $table, PrescriptionVersion $version): object
{
    return match ($table) {
        'prescription_items' => PrescriptionItem::factory()->create(['version_id' => $version->id]),
        'prescription_tests' => PrescriptionTest::factory()->create(['version_id' => $version->id]),
        'prescription_warnings' => PrescriptionWarning::factory()->create(['version_id' => $version->id]),
        default => throw new InvalidArgumentException($table),
    };
}

it('builds a row with every factory of the module', function (): void {
    schemaAccepts(function (): void {
        foreach ([Prescription::class, PrescriptionVersion::class, PrescriptionItem::class, PrescriptionTest::class,
            PrescriptionWarning::class, PrescriptionShare::class, FollowUpPlan::class, MedicationReminder::class,
            Medicine::class, MedicineImportBatch::class, MedicineInteraction::class, MedicineRule::class] as $model) {
            $model::factory()->create();
        }
        PrescriptionVersion::factory()->signed()->create();
    });
});

describe('prescriptions', function (): void {
    it('refuses a status outside the list and keeps numbers and QR tokens unique', function (): void {
        $prescription = Prescription::factory()->create();

        schemaRefuses(fn () => Prescription::factory()->create(['status' => 'void']), 'prescriptions_status_check');
        schemaRefuses(fn () => Prescription::factory()->create(['number' => $prescription->number]), 'prescriptions_number_unique');
        schemaRefuses(fn () => Prescription::factory()->create(['qr_token' => $prescription->qr_token]), 'prescriptions_qr_token_unique');
    });

    it("names its consult's patient and doctor (composite FKs, decision 4)", function (): void {
        $consult = Consult::factory()->inProgress()->create();

        schemaRefuses(fn () => Prescription::factory()->create(['consult_id' => $consult->id, 'person_id' => Person::factory()]), 'prescriptions_consult_person_foreign');
        schemaRefuses(fn () => Prescription::factory()->create(['consult_id' => $consult->id, 'doctor_id' => Doctor::factory()]), 'prescriptions_consult_doctor_foreign');
        schemaAccepts(fn () => Prescription::factory()->create(['consult_id' => $consult->id]));
    });

    it('refuses a prescription on a consult that has no doctor yet', function (): void {
        $booking = Booking::factory()->instant()->create();
        $consult = Consult::factory()->create(['booking_id' => $booking->id, 'status' => 'waiting']);

        schemaRefuses(fn () => Prescription::factory()->create(['consult_id' => $consult->id, 'doctor_id' => Doctor::factory()]), 'prescriptions_consult_doctor_foreign');
    });

    it('never changes consult, person, doctor, number or QR token', function (string $column): void {
        $prescription = Prescription::factory()->create();
        $other = Prescription::factory()->create();

        schemaRefuses(fn () => DB::table('prescriptions')->where('id', $prescription->id)->update([$column => $column === 'number' ? 'RX-2026-999999' : ($column === 'qr_token' ? 'NEWTOKEN' : $other->{$column})]), 'consult, person, doctor, number and qr_token never change');
    })->with(['consult_id', 'person_id', 'doctor_id', 'number', 'qr_token']);

    it('points current_version_id only at a version of the same prescription (deferred composite FK)', function (): void {
        $version = PrescriptionVersion::factory()->create();
        $foreign = PrescriptionVersion::factory()->create();
        $prescription = Prescription::query()->findOrFail($version->prescription_id);

        schemaRefuses(function () use ($prescription, $foreign): void {
            $prescription->update(['current_version_id' => $foreign->id]);
            DB::statement('SET CONSTRAINTS prescriptions_current_version_foreign IMMEDIATE');
        }, 'prescriptions_current_version_foreign');
        schemaAccepts(function () use ($prescription, $version): void {
            $prescription->update(['current_version_id' => $version->id]);
            DB::statement('SET CONSTRAINTS prescriptions_current_version_foreign IMMEDIATE');
        });
    });

    it('keeps the consult and the prescription while rows point at them (RESTRICT)', function (): void {
        $version = PrescriptionVersion::factory()->create();
        $prescription = Prescription::query()->findOrFail($version->prescription_id);

        schemaRefuses(fn () => Consult::query()->whereKey($prescription->consult_id)->delete(), 'prescriptions_consult');
        schemaRefuses(fn () => $prescription->delete(), 'prescription_versions_prescription_id_foreign');
    });
});

describe('prescription_versions: shape', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => PrescriptionVersion::factory()->create($values), $constraint);
    })->with([
        'version 0' => [['version_no' => 0, 'amend_reason' => 'x'], 'prescription_versions_version_no_check'],
        'follow-up after 0 days' => [['follow_up_after_days' => 0], 'prescription_versions_follow_up_after_days_check'],
        'mode_at_sign' => [['mode_at_sign' => 'chat'], 'prescription_versions_mode_at_sign_check'],
        'paper size' => [['paper_size' => 'Letter'], 'prescription_versions_paper_size_check'],
        'amend without a reason' => [['version_no' => 2], 'prescription_versions_amend_reason_check'],
        'negative video seconds' => [['video_seconds_at_sign' => -1], 'prescription_versions_video_seconds_at_sign_check'],
        'missing rule set' => [['rule_set_id' => rxMissingId()], 'prescription_versions_rule_set_id_foreign'],
    ]);

    it('refuses a status outside the list', function (): void {
        // On insert the guard refuses any status but draft first, so the list is proven on an update.
        $version = PrescriptionVersion::factory()->create();

        schemaRefuses(fn () => $version->update(['status' => 'void']), 'prescription_versions_status_check');
    });

    it('is created as a draft only, so every signature goes through the signing update (R3)', function (string $status): void {
        schemaRefuses(fn () => PrescriptionVersion::factory()->create(['status' => $status, 'cancel_reason' => 'x']), 'a version is created as a draft');
    })->with(['signed', 'superseded', 'cancelled']);

    it('refuses a draft carrying a signature time', function (): void {
        schemaRefuses(fn () => PrescriptionVersion::factory()->create(['signed_at' => CarbonImmutable::now()]), 'a version is created as a draft');
    });

    it('checks the version against a medicine_rules rule set only', function (): void {
        schemaRefuses(fn () => PrescriptionVersion::factory()->create(['rule_set_id' => MedicineRuleFactory::draftRuleSetId('danger_signs')]), 'is of kind danger_signs, not medicine_rules');

        $version = PrescriptionVersion::factory()->create();
        schemaRefuses(fn () => $version->update(['rule_set_id' => MedicineRuleFactory::draftRuleSetId('hospitals')]), 'is of kind hospitals, not medicine_rules');
    });

    it('keeps one draft and one signed version per prescription', function (): void {
        [$signed, $draft] = rxSignedAndDraft();

        schemaRefuses(fn () => PrescriptionVersion::factory()->create(['prescription_id' => $draft->prescription_id, 'version_no' => 3, 'amend_reason' => 'again']), 'prescription_versions_one_draft_unique');
        schemaRefuses(fn () => $draft->update(PrescriptionVersionFactory::signature($draft)), 'prescription_versions_one_signed_unique');
        // The amend order: supersede the old version first, then sign the new one.
        schemaAccepts(function () use ($signed, $draft): void {
            $signed->update(['status' => 'superseded']);
            $draft->update(PrescriptionVersionFactory::signature($draft));
        });
        schemaRefuses(fn () => PrescriptionVersion::factory()->create(['prescription_id' => $draft->prescription_id, 'version_no' => 2, 'amend_reason' => 'x']), 'prescription_versions_prescription_version_unique');
    });

    it('stores the clinical text encrypted', function (): void {
        $version = PrescriptionVersion::factory()->create(['diagnosis_enc' => 'Typhoid fever', 'findings_enc' => 'Rose spots']);

        $raw = DB::table('prescription_versions')->where('id', $version->id)->first();
        expect($raw->diagnosis_enc)->not->toContain('Typhoid')
            ->and($raw->findings_enc)->not->toContain('Rose')
            ->and($version->fresh()?->diagnosis_enc)->toBe('Typhoid fever');
    });
});

describe('prescription_versions: signing (decision 7, R3)', function (): void {
    it('signs a draft: status signed, every signature column, the hash read back', function (): void {
        $signed = rxSign(PrescriptionVersion::factory()->create());
        $hash = (string) $signed->content_hash;

        expect($signed->status)->toBe('signed')
            ->and($signed->signed_at)->not->toBeNull()
            ->and(strlen($hash))->toBe(32)
            ->and(PrescriptionVersion::query()->where('content_hash', Bytea::literal($hash))->count())->toBe(1);
    });

    it('refuses an incomplete or malformed signature', function (array $override, string $message): void {
        $version = PrescriptionVersion::factory()->create();

        schemaRefuses(fn () => $version->update([...PrescriptionVersionFactory::signature($version), ...$override]), $message);
    })->with([
        'no signed_at' => [['signed_at' => null], 'prescription_versions_seal_check'],
        'no signer' => [['signed_by_doctor_id' => null], 'the login of this doctor has ended'],
        'no method' => [['signature_method' => null], 'prescription_versions_signature_check'],
        'no content hash' => [['content_hash' => null], 'prescription_versions_signature_check'],
        'no device session' => [['signed_device_session_id' => null], 'the login of this doctor has ended'],
        'method outside the list' => [['signature_method' => 'pen'], 'prescription_versions_signature_method_check'],
        'hash of 31 bytes' => [['content_hash' => random_bytes(31)], 'prescription_versions_content_hash_check'],
        'no mode snapshot' => [['mode_at_sign' => null], 'prescription_versions_sign_snapshot_check'],
        'no video seconds snapshot' => [['video_seconds_at_sign' => null], 'prescription_versions_sign_snapshot_check'],
        'no diagnosis' => [['diagnosis_enc' => null], 'prescription_versions_diagnosis_check'],
        'signed but left a draft' => [['status' => 'draft'], 'signing makes the status signed, not draft'],
        'signed straight to superseded' => [['status' => 'superseded'], 'signing makes the status signed, not superseded'],
        'signed straight to cancelled' => [['status' => 'cancelled', 'cancel_reason' => 'x'], 'signing makes the status signed, not cancelled'],
    ]);

    it('refuses the status signed without a signature', function (): void {
        $version = PrescriptionVersion::factory()->create();

        schemaRefuses(fn () => $version->update(['status' => 'signed']), 'prescription_versions_signed_status_check');
    });

    it("lets only the prescription's own doctor sign", function (): void {
        $version = PrescriptionVersion::factory()->create();

        schemaRefuses(fn () => $version->update([...PrescriptionVersionFactory::signature($version), 'signed_by_doctor_id' => Doctor::factory()->create()->id]), 'the login of this doctor has ended');
    });

    it('signs only against the rule set active at that moment', function (string $status): void {
        $ruleSetId = MedicineRuleFactory::draftRuleSetId();
        $version = PrescriptionVersion::factory()->create(['rule_set_id' => $ruleSetId]);
        if ($status !== 'draft') {
            DB::table('rule_sets')->where('id', $ruleSetId)->update(['status' => $status]);
        }

        schemaRefuses(fn () => $version->update(PrescriptionVersionFactory::signature($version)), "signing needs the active medicine rule set, rule set {$ruleSetId} is {$status}");
    })->with(['draft', 'in_review']);

    it('refuses signing once the rule set the draft was checked against has been retired', function (): void {
        $version = PrescriptionVersion::factory()->create();
        DB::table('rule_sets')->where('id', $version->rule_set_id)->update(['status' => 'retired']);

        schemaRefuses(fn () => $version->update(PrescriptionVersionFactory::signature($version)), 'is retired');
    });
});

describe('prescription_versions: a signed version is frozen (R3)', function (): void {
    it('refuses changing any content of a signed version', function (string $column, mixed $value): void {
        $signed = rxSign(PrescriptionVersion::factory()->create());
        $value = $value === 'other doctor' ? Doctor::factory()->create()->id : $value;

        schemaRefuses(fn () => $signed->update([$column => $value]), 'a signed version is frozen');
    })->with([
        'diagnosis' => ['diagnosis_enc', 'Something else'],
        'diagnosis code' => ['diagnosis_code', 'A01.0'],
        'findings' => ['findings_enc', 'Changed later'],
        'advice' => ['advice_bn', 'Changed advice'],
        'follow-up days' => ['follow_up_after_days', 30],
        'signed time' => ['signed_at', CarbonImmutable::now()->addDay()],
        'signer' => ['signed_by_doctor_id', 'other doctor'],
        'content hash' => ['content_hash', random_bytes(32)],
        'method' => ['signature_method', 'session_plus_biometric'],
        'mode snapshot' => ['mode_at_sign', 'audio'],
        'video seconds snapshot' => ['video_seconds_at_sign', 1],
        'version number' => ['version_no', 9],
        'paper size' => ['paper_size', 'A5'],
        'amend reason' => ['amend_reason', 'added later'],
        'AI draft' => ['ai_draft_id', rxMissingId()],
    ]);

    it('refuses moving a signed version back to draft, or a superseded one anywhere', function (): void {
        $signed = rxSign(PrescriptionVersion::factory()->create());

        schemaRefuses(fn () => DB::table('prescription_versions')->where('id', $signed->id)->update(['status' => 'draft']), 'may only move from signed to superseded or cancelled');

        $signed->update(['status' => 'superseded']);
        schemaRefuses(fn () => $signed->update(['status' => 'signed']), 'may only move from signed to superseded or cancelled (superseded to signed)');
        schemaRefuses(fn () => $signed->update(rxTo('cancelled')), 'may only move from signed to superseded or cancelled (superseded to cancelled)');
    });

    it('allows signed -> cancelled with its reason, and nothing after', function (): void {
        $id = rxSign(PrescriptionVersion::factory()->create())->id;
        // A fresh model per write: a refused update leaves its attributes dirty on the model.
        $row = fn (): PrescriptionVersion => PrescriptionVersion::query()->findOrFail($id);

        schemaRefuses(fn () => $row()->update([...rxTo('cancelled'), 'cancel_reason' => null]), 'prescription_versions_cancel_reason_check');
        schemaRefuses(fn () => $row()->update(['cancel_reason' => 'Wrong patient']), 'the cancel reason is written only with the cancel');
        schemaAccepts(fn () => $row()->update(rxTo('cancelled')));
        schemaRefuses(fn () => $row()->update(['cancel_reason' => 'Another reason']), 'the cancel reason is written only with the cancel');
        schemaRefuses(fn () => $row()->update(['status' => 'signed']), 'may only move from signed to superseded or cancelled');
        schemaRefuses(fn () => $row()->update(['diagnosis_enc' => 'Rewritten']), 'a signed version is frozen');
    });

    it('sets the PDF of a signed version once, also after it was superseded', function (): void {
        $signed = rxSign(PrescriptionVersion::factory()->create());
        $pdf = VoiceNoteFactory::sampleFileId();

        schemaAccepts(fn () => $signed->update(['pdf_file_id' => $pdf]));
        schemaRefuses(fn () => $signed->update(['pdf_file_id' => VoiceNoteFactory::sampleFileId()]), 'the PDF of a signed version is set once');
        schemaRefuses(fn () => $signed->update(['pdf_file_id' => null]), 'the PDF of a signed version is set once');

        $other = rxSign(PrescriptionVersion::factory()->create());
        $other->update(['status' => 'superseded']);
        schemaAccepts(fn () => $other->update(['pdf_file_id' => VoiceNoteFactory::sampleFileId()]));
    });

    it('freezes a cancelled draft too', function (): void {
        $version = PrescriptionVersion::factory()->create();
        $version->update(rxTo('cancelled', 'Started on the wrong consult'));

        $row = fn (): PrescriptionVersion => PrescriptionVersion::query()->findOrFail($version->id);

        schemaRefuses(fn () => $row()->update(['advice_bn' => 'Changed']), 'a cancelled version never changes');
        schemaRefuses(fn () => $row()->update(['status' => 'draft']), 'a cancelled version never changes');
    });

    it('never moves a draft to another prescription or version number', function (): void {
        $version = PrescriptionVersion::factory()->create();
        $other = Prescription::factory()->create();

        schemaRefuses(fn () => $version->update(['prescription_id' => $other->id]), 'prescription_id and version_no never change');
        schemaRefuses(fn () => $version->update(['version_no' => 2, 'amend_reason' => 'x']), 'prescription_id and version_no never change');
    });

    it('never deletes a signed, superseded or signed-then-cancelled version', function (string $after): void {
        $signed = rxSign(PrescriptionVersion::factory()->create());
        if ($after !== 'signed') {
            $signed->update(rxTo($after));
        }

        schemaRefuses(fn () => DB::table('prescription_versions')->where('id', $signed->id)->delete(), 'a signed version is never deleted');
    })->with(['signed', 'superseded', 'cancelled']);

    it('refuses TRUNCATE of versions and of every child table', function (): void {
        PrescriptionVersionFactory::sign(rxDraftWithChildren());

        // What waits for the end of the transaction (current_version_id, the label) would block a TRUNCATE before any rule.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        // Referenced tables: PostgreSQL's FK rule refuses a plain TRUNCATE first; CASCADE reaches the triggers.
        schemaRefuses(fn () => DB::statement('TRUNCATE prescription_versions'), 'cannot truncate a table referenced in a foreign key constraint');
        schemaRefuses(fn () => DB::statement('TRUNCATE prescription_versions CASCADE'), 'TRUNCATE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE prescription_items CASCADE'), 'TRUNCATE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE prescription_tests'), 'prescription_tests: TRUNCATE refused');
        // The part of a warning that only one doctor sees hangs on it (017020).
        schemaRefuses(fn () => DB::statement('TRUNCATE prescription_warnings'), 'cannot truncate a table referenced in a foreign key constraint');
        schemaRefuses(fn () => DB::statement('TRUNCATE prescription_warnings, prescription_private_warnings'), 'prescription_warnings: TRUNCATE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE prescription_private_warnings'), 'prescription_private_warnings: TRUNCATE refused');
        expect(PrescriptionItem::query()->count())->toBe(1);
    });

    it('deletes a draft version together with its items, tests and warnings (CASCADE)', function (): void {
        $version = rxDraftWithChildren();

        schemaAccepts(fn () => PrescriptionVersion::query()->whereKey($version->id)->delete());

        expect(PrescriptionItem::query()->where('version_id', $version->id)->count())->toBe(0)
            ->and(PrescriptionTest::query()->where('version_id', $version->id)->count())->toBe(0)
            ->and(PrescriptionWarning::query()->where('version_id', $version->id)->count())->toBe(0);
    });
});

describe('prescription items, tests and warnings: frozen with their signed version (R3)', function (): void {
    it('refuses inserting into a version that is not a draft', function (string $table, string $state): void {
        $version = rxSign(PrescriptionVersion::factory()->create());
        if ($state !== 'signed') {
            $version->update(rxTo($state));
        }

        schemaRefuses(fn () => rxChildIn($table, $version), "{$table}: prescription version {$version->id} is {$state}, its rows are frozen");
    })->with(['prescription_items', 'prescription_tests', 'prescription_warnings'])->with(['signed', 'superseded', 'cancelled']);

    it('refuses updating or deleting a row of a signed version', function (string $table): void {
        $version = PrescriptionVersion::factory()->create();
        $row = rxChildIn($table, $version);
        rxSign($version);
        $query = fn () => DB::table($table)->where('id', $row->id);

        schemaRefuses(fn () => $query()->update(['created_at' => CarbonImmutable::now()]), 'its rows are frozen');
        schemaRefuses(fn () => $query()->delete(), 'its rows are frozen');
    })->with(['prescription_items', 'prescription_tests', 'prescription_warnings']);

    it('refuses moving a row out of a signed version, or into one', function (string $table): void {
        [$signed, $draft] = rxSignedAndDraft();
        $inSigned = DB::table($table)->where('version_id', $signed->id)->whereRaw($table === 'prescription_warnings' ? 'item_id IS NULL' : 'true')->value('id');
        $inDraft = rxChildIn($table, $draft);

        schemaRefuses(fn () => DB::table($table)->where('id', $inSigned)->update(['version_id' => $draft->id]), "prescription version {$signed->id} is signed");
        schemaRefuses(fn () => DB::table($table)->where('id', $inDraft->id)->update(['version_id' => $signed->id]), "prescription version {$signed->id} is signed");
    })->with(['prescription_items', 'prescription_tests', 'prescription_warnings']);

    it('allows every write while the version is a draft', function (string $table): void {
        $version = PrescriptionVersion::factory()->create();

        schemaAccepts(function () use ($table, $version): void {
            $row = rxChildIn($table, $version);
            DB::table($table)->where('id', $row->id)->update(['updated_at' => CarbonImmutable::now()]);
            DB::table($table)->where('id', $row->id)->delete();
        });
    })->with(['prescription_items', 'prescription_tests', 'prescription_warnings']);
});

describe('prescription_items', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => PrescriptionItem::factory()->create($values), $constraint);
    })->with([
        'name not in capitals' => [['name_snapshot' => 'Napa'], 'prescription_items_name_capitals_check'],
        'route' => [['route' => 'iv drip'], 'prescription_items_route_check'],
        'duration 0' => [['duration_days' => 0], 'prescription_items_duration_days_check'],
        'timing_kind' => [['timing_kind' => 'anytime'], 'prescription_items_timing_kind_check'],
        'timing 0 minutes' => [['timing_kind' => 'before_food', 'timing_minutes' => 0], 'prescription_items_timing_minutes_check'],
        'timing 241 minutes' => [['timing_kind' => 'before_food', 'timing_minutes' => 241], 'prescription_items_timing_minutes_check'],
        'minutes with food' => [['timing_kind' => 'with_food', 'timing_minutes' => 10], 'prescription_items_timing_minutes_kind_check'],
        // spec/02 wrote "timing_minutes IS NULL OR timing_kind IN (...)", which a NULL kind passes.
        'minutes without a kind' => [['timing_kind' => null, 'timing_minutes' => 10], 'prescription_items_timing_minutes_kind_check'],
        'negative morning dose' => [['dose_morning' => '-1.0'], 'prescription_items_dose_morning_check'],
        'negative noon dose' => [['dose_noon' => '-0.5'], 'prescription_items_dose_noon_check'],
        'negative night dose' => [['dose_night' => '-1.0'], 'prescription_items_dose_night_check'],
        'only two dose marks' => [['dose_noon' => null], 'prescription_items_dose_marks_check'],
        'blocked medicine' => [['list_tag_snapshot' => 'blocked'], 'prescription_items_list_tag_snapshot_check'],
        'prior evidence without the document' => [['prior_evidence_confirmed' => true], 'prescription_items_prior_evidence_check'],
        'missing medicine' => [['medicine_id' => rxMissingId()], 'prescription_items_medicine_id_foreign'],
    ]);

    it('accepts the edges: half a tablet, 240 minutes before food, no dose marks, a confirmed prior document', function (): void {
        schemaAccepts(function (): void {
            PrescriptionItem::factory()->create(['dose_morning' => '0.5', 'dose_noon' => '0.0', 'dose_night' => '0.5', 'dose' => '0.5-0-0.5']);
            PrescriptionItem::factory()->create(['timing_kind' => 'before_food', 'timing_minutes' => 240]);
            PrescriptionItem::factory()->create(['schedule_kind' => 'as_needed', 'dose_morning' => null, 'dose_noon' => null, 'dose_night' => null, 'dose_amount' => '1.0', 'max_per_day' => '4.0', 'dose' => 'as needed']);
            PrescriptionItem::factory()->create(['prior_evidence_vault_item_id' => VaultItem::factory(), 'prior_evidence_confirmed' => true]);
        });
        expect(PrescriptionItem::query()->where('dose_morning', '0.5')->value('dose_morning'))->toBe('0.5');
    });

    it('keeps the medicine while an item points at it (RESTRICT)', function (): void {
        $item = PrescriptionItem::factory()->create(['medicine_id' => Medicine::factory()]);

        schemaRefuses(fn () => Medicine::query()->whereKey($item->medicine_id)->delete(), 'prescription_items_medicine_id_foreign');
    });
});

describe('prescription_tests', function (): void {
    it('needs a test name', function (): void {
        schemaRefuses(fn () => PrescriptionTest::factory()->create(['test_name' => null]), 'not-null constraint');
    });
});

describe('prescription_warnings', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => PrescriptionWarning::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'other'], 'prescription_warnings_kind_check'],
        'severity' => [['severity' => 'fatal'], 'prescription_warnings_severity_check'],
        'serious without an override reason' => [['severity' => 'serious'], 'prescription_warnings_override_check'],
    ]);

    it("ties a warning's item to the warning's version (R9) and goes with the item (CASCADE)", function (): void {
        $item = PrescriptionItem::factory()->create();
        $otherVersion = PrescriptionVersion::factory()->create();

        schemaRefuses(fn () => PrescriptionWarning::factory()->create(['version_id' => $otherVersion->id, 'item_id' => $item->id]), 'prescription_warnings_item_version_foreign');
        $warning = PrescriptionWarning::factory()->create(['version_id' => $item->version_id, 'item_id' => $item->id, 'severity' => 'serious', 'override_reason_enc' => 'Benefit outweighs risk']);

        $item->delete();
        expect(PrescriptionWarning::query()->whereKey($warning->id)->exists())->toBeFalse();
    });
});

describe('shares, follow-up plans and reminders need a signed version (R9)', function (): void {
    it('refuses them on a draft, superseded or cancelled version', function (string $state): void {
        $version = PrescriptionVersion::factory()->create();
        $item = PrescriptionItem::factory()->create(['version_id' => $version->id]);
        if ($state !== 'draft') {
            rxSign($version);
            $version->update(rxTo($state));
        }
        $person = Prescription::query()->whereKey($version->prescription_id)->value('person_id');

        schemaRefuses(fn () => PrescriptionShare::factory()->create(['version_id' => $version->id, 'consent_record_id' => ConsentRecord::factory()->create(['person_id' => $person])->id]), "prescription_shares: prescription version {$version->id} is {$state}");
        schemaRefuses(fn () => FollowUpPlan::factory()->create(['version_id' => $version->id]), "follow_up_plans: prescription version {$version->id} is {$state}");
        schemaRefuses(fn () => MedicationReminder::factory()->create(['prescription_item_id' => $item->id, 'person_id' => $person]), "medication_reminders: prescription version {$version->id} is {$state}");
    })->with(['draft', 'superseded', 'cancelled']);

    it('refuses moving a share or a plan onto a version that is not signed', function (): void {
        $share = PrescriptionShare::factory()->create();
        $plan = FollowUpPlan::factory()->create();
        $draft = PrescriptionVersion::factory()->create();

        schemaRefuses(fn () => $share->update(['version_id' => $draft->id]), 'only a signed version can be used');
        schemaRefuses(fn () => $plan->update(['version_id' => $draft->id]), 'only a signed version can be used');
    });

    it("refuses a reminder for another person than the prescription's patient", function (): void {
        $reminder = MedicationReminder::factory()->create();
        $stranger = Person::factory()->create();

        schemaRefuses(fn () => MedicationReminder::factory()->create(['prescription_item_id' => $reminder->prescription_item_id, 'person_id' => $stranger->id]), 'is not the patient');
        schemaRefuses(fn () => $reminder->update(['person_id' => $stranger->id]), 'is not the patient');
    });

    it("refuses a pharmacy share on another person's consent record", function (): void {
        $version = PrescriptionVersion::factory()->signed()->create();

        schemaRefuses(fn () => PrescriptionShare::factory()->create(['version_id' => $version->id, 'consent_record_id' => ConsentRecord::factory()]), "is not the patient's own");
    });

    it('keeps working after the version is superseded: a later status change of the plan or reminder is allowed', function (): void {
        $reminder = MedicationReminder::factory()->create();
        $plan = FollowUpPlan::factory()->create();
        PrescriptionVersion::query()->whereKey($plan->version_id)->update(['status' => 'superseded']);
        $itemVersion = PrescriptionItem::query()->whereKey($reminder->prescription_item_id)->value('version_id');
        PrescriptionVersion::query()->whereKey($itemVersion)->update(['status' => 'superseded']);

        schemaAccepts(function () use ($reminder, $plan): void {
            $reminder->update(['is_active' => false]);
            $plan->update(['status' => 'skipped']);
        });
    });

    it('keeps the signed version while a share or plan points at it (RESTRICT, and the version guard)', function (): void {
        $plan = FollowUpPlan::factory()->create();

        schemaRefuses(fn () => DB::table('prescription_versions')->where('id', $plan->version_id)->delete(), 'a signed version is never deleted');
    });
});

describe('prescription_shares, follow_up_plans, medication_reminders: columns', function (): void {
    it('refuses values outside the rules', function (): void {
        schemaRefuses(fn () => FollowUpPlan::factory()->create(['mode' => 'chat']), 'follow_up_plans_mode_check');
        schemaRefuses(fn () => FollowUpPlan::factory()->create(['status' => 'lost']), 'follow_up_plans_status_check');
        schemaRefuses(fn () => FollowUpPlan::factory()->create(['status' => 'booked']), 'follow_up_plans_booked_check');
        schemaRefuses(fn () => MedicationReminder::factory()->create(['ends_on' => CarbonImmutable::now()->subDay()->toDateString()]), 'medication_reminders_dates_check');
        schemaRefuses(fn () => MedicationReminder::factory()->create(['times_local' => []]), 'medication_reminders_times_check');
    });

    // The WP-05 columns were joined in 2026_12_14_001900 (CrossForeignKeysTest proves the pharmacy and partner rules).
    it('refuses a made-up partner or service order since WP-05 joined them, and reads reminder times back', function (): void {
        schemaRefuses(fn () => PrescriptionShare::factory()->create(['partner_id' => rxMissingId()]), 'prescription_shares_partner_id_foreign');
        schemaRefuses(fn () => PrescriptionShare::factory()->create(['service_order_id' => rxMissingId()]), 'prescription_shares_service_order_foreign');
        $share = PrescriptionShare::factory()->create();
        $reminder = MedicationReminder::factory()->create(['times_local' => ['08:00', '22:00']]);

        expect($share->exists)->toBeTrue()
            ->and($reminder->fresh()?->times_local)->toBe(['08:00:00', '22:00:00']);
    });

    it('accepts a booked follow-up with its booking', function (): void {
        schemaAccepts(fn () => FollowUpPlan::factory()->create(['status' => 'booked', 'booking_id' => Booking::factory()]));
    });
});

describe('medicine_import_batches, medicines, medicine_interactions', function (): void {
    it('refuses values outside the rules', function (): void {
        schemaRefuses(fn () => MedicineImportBatch::factory()->create(['source' => 'internet']), 'medicine_import_batches_source_check');
        schemaRefuses(fn () => MedicineImportBatch::factory()->create(['status' => 'deleted']), 'medicine_import_batches_status_check');
        schemaRefuses(fn () => MedicineImportBatch::factory()->create(['row_count' => -1]), 'medicine_import_batches_row_count_check');
        schemaRefuses(fn () => MedicineInteraction::factory()->create(['generic_a' => 'zinc', 'generic_b' => 'aspirin']), 'medicine_interactions_order_check');
        schemaRefuses(fn () => MedicineInteraction::factory()->create(['generic_a' => 'aspirin', 'generic_b' => 'aspirin']), 'medicine_interactions_order_check');
        schemaRefuses(fn () => MedicineInteraction::factory()->create(['severity' => 'deadly']), 'medicine_interactions_severity_check');
    });

    it('keeps one active import batch and one row per interaction pair', function (): void {
        MedicineImportBatch::factory()->create(['status' => 'active']);
        MedicineInteraction::factory()->create(['generic_a' => 'aspirin', 'generic_b' => 'warfarin']);

        schemaRefuses(fn () => MedicineImportBatch::factory()->create(['status' => 'active']), 'medicine_import_batches_one_active_unique');
        schemaAccepts(fn () => MedicineImportBatch::factory()->create(['status' => 'replaced']));
        schemaRefuses(fn () => MedicineInteraction::factory()->create(['generic_a' => 'aspirin', 'generic_b' => 'warfarin']), 'medicine_interactions_live_unique');
    });

    it('keeps an import batch while medicines point at it (RESTRICT)', function (): void {
        $medicine = Medicine::factory()->create();

        schemaRefuses(fn () => MedicineImportBatch::query()->whereKey($medicine->import_batch_id)->delete(), 'medicines_import_batch_id_foreign');
    });
});

describe('medicine_rules', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => MedicineRule::factory()->create($values), $constraint);
    })->with([
        'match_type' => [['match_type' => 'brand', 'generic_name' => null, 'medicine_id' => fn () => Medicine::factory()->create()->id], 'medicine_rules_match_type_check'],
        'neither generic nor medicine' => [['match_type' => 'medicine', 'generic_name' => null], 'medicine_rules_target_check'],
        'generic rule without its generic' => [['generic_name' => null, 'medicine_id' => fn () => Medicine::factory()->create()->id], 'medicine_rules_match_target_check'],
        'list_tag' => [['list_tag' => 'C'], 'medicine_rules_list_tag_check'],
        'on_violation' => [['on_violation' => 'ignore'], 'medicine_rules_on_violation_check'],
        'blocked but only warned' => [['list_tag' => 'blocked', 'on_violation' => 'warn', 'reason_en' => 'Never by video'], 'medicine_rules_blocked_check'],
        'warn without a reason' => [['on_violation' => 'warn'], 'medicine_rules_reason_check'],
        'conditions not an object' => [['applies_when' => ['audio']], 'medicine_rules_applies_when_check'],
    ]);

    it('names exactly one target, matching its match_type', function (): void {
        $medicine = Medicine::factory()->create();

        schemaRefuses(fn () => MedicineRule::factory()->create(['medicine_id' => $medicine->id]), 'medicine_rules_target_check');
        schemaRefuses(fn () => MedicineRule::factory()->create(['match_type' => 'medicine']), 'medicine_rules_match_target_check');
        schemaAccepts(fn () => MedicineRule::factory()->create(['match_type' => 'medicine', 'generic_name' => null, 'medicine_id' => $medicine->id, 'list_tag' => 'blocked', 'on_violation' => 'refuse', 'reason_en' => 'Not by telemedicine']));
    });

    it('keeps one row per target and tag in a rule set, NULL counting as a value', function (): void {
        $rule = MedicineRule::factory()->create();

        schemaRefuses(fn () => MedicineRule::factory()->create(['rule_set_id' => $rule->rule_set_id, 'generic_name' => $rule->generic_name]), 'medicine_rules_entry_unique');
        schemaAccepts(fn () => MedicineRule::factory()->create(['rule_set_id' => $rule->rule_set_id, 'generic_name' => $rule->generic_name, 'list_tag' => 'A']));
    });

    it('refuses rows in a rule set that is not a draft (decision 6, R8)', function (string $status): void {
        // An active set is made with one entry (an empty list is never published, plan-WP-09 decision 17).
        $ruleSetId = $status === 'active' ? RuleSetFixtures::activeSet(RuleSetKind::MedicineRules) : MedicineRuleFactory::draftRuleSetId();
        if ($status !== 'active') {
            DB::table('rule_sets')->where('id', $ruleSetId)->update(['status' => $status]);
        }

        schemaRefuses(fn () => MedicineRule::factory()->create(['rule_set_id' => $ruleSetId]), "rule set {$ruleSetId} is {$status}, its entries are frozen");
    })->with(['in_review', 'active']);

    it('refuses rows in a rule set of another kind', function (): void {
        schemaRefuses(fn () => MedicineRule::factory()->create(['rule_set_id' => MedicineRuleFactory::draftRuleSetId('danger_signs')]), 'is of kind danger_signs, not medicine_rules');
    });

    it('lets a draft rule set change its rows, and freezes them once it leaves draft', function (): void {
        $rule = MedicineRule::factory()->create();
        $spare = MedicineRule::factory()->create(['rule_set_id' => $rule->rule_set_id]);

        schemaAccepts(fn () => $rule->update(['note' => 'checked by the medical lead']));
        schemaAccepts(fn () => $spare->delete());

        DB::table('rule_sets')->where('id', $rule->rule_set_id)->update(['status' => 'in_review']);
        schemaRefuses(fn () => $rule->update(['list_tag' => 'A']), 'its entries are frozen');
        schemaRefuses(fn () => $rule->delete(), 'its entries are frozen');
        schemaRefuses(fn () => DB::statement('TRUNCATE medicine_rules'), 'append-only table medicine_rules: TRUNCATE refused');
    });

    it('refuses moving a row out of a frozen rule set or into one', function (): void {
        $frozen = MedicineRule::factory()->create();
        $draftRule = MedicineRule::factory()->create();
        DB::table('rule_sets')->where('id', $frozen->rule_set_id)->update(['status' => 'in_review']);

        $frozenSet = $frozen->rule_set_id;
        $draftSet = $draftRule->rule_set_id;

        schemaRefuses(fn () => DB::table('medicine_rules')->where('id', $frozen->id)->update(['rule_set_id' => $draftSet]), "rule set {$frozenSet} is in_review");
        schemaRefuses(fn () => DB::table('medicine_rules')->where('id', $draftRule->id)->update(['rule_set_id' => $frozenSet]), "rule set {$frozenSet} is in_review");
    });

    it('refuses changing the kind of a rule set that holds medicine rules', function (): void {
        $rule = MedicineRule::factory()->create();

        schemaRefuses(fn () => DB::table('rule_sets')->where('id', $rule->rule_set_id)->update(['kind' => 'danger_signs']), 'kind cannot change while medicine_rules holds its entries');
    });

    it('keeps the rule set and the medicine while rows point at them (RESTRICT)', function (): void {
        $rule = MedicineRule::factory()->create(['match_type' => 'medicine', 'generic_name' => null, 'medicine_id' => Medicine::factory()]);

        schemaRefuses(fn () => Medicine::query()->whereKey($rule->medicine_id)->delete(), 'medicine_rules_medicine_id_foreign');
        schemaRefuses(fn () => DB::table('rule_sets')->where('id', $rule->rule_set_id)->delete(), 'medicine_rules_rule_set_id_foreign');
    });
});
