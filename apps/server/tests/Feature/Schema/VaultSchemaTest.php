<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\CriticalValueRule;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use Database\Factories\Vault\CriticalValueRuleFactory;
use Database\Factories\Vault\VaultItemFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * M07 Health record vault (spec/02 section 8, plan-WP-04 step 2 group B): what the database itself refuses.
 */

/** A uuid that matches no row. */
function vaultMissingId(): string
{
    return (string) Str::uuid7();
}

/** Move a draft rule set to $status (published states carry who and when, as rule_sets requires). */
function vaultMoveRuleSet(string $ruleSetId, string $status): void
{
    $published = in_array($status, ['active', 'retired'], true)
        ? ['published_by' => SystemActor::ID, 'published_at' => now()]
        : [];
    DB::table('rule_sets')->where('id', $ruleSetId)->update(['status' => $status, ...$published]);
}

describe('vault_items', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => VaultItem::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'x_ray'], 'vault_items_kind_check'],
        'source' => [['source' => 'email'], 'vault_items_source_check'],
        'status' => [['status' => 'archived'], 'vault_items_status_check'],
        'deleted without a time' => [['status' => 'deleted', 'deleted_at' => null], 'vault_items_deleted_check'],
        'a removal time on an active item' => [['status' => 'active', 'deleted_at' => '2026-12-13 10:00:00+00'], 'vault_items_deleted_check'],
        'missing person' => [['person_id' => vaultMissingId()], 'vault_items_person_id_foreign'],
        'missing file' => [['file_id' => vaultMissingId()], 'vault_items_file_id_foreign'],
        'missing uploader' => [['uploaded_by' => vaultMissingId()], 'vault_items_uploaded_by_foreign'],
    ]);

    it('accepts every spec kind and source, a hidden item and a removed one', function (): void {
        schemaAccepts(function (): void {
            foreach (['report', 'image', 'prescription', 'consult_note', 'lab_result', 'discharge', 'other'] as $kind) {
                VaultItem::factory()->create(['kind' => $kind]);
            }
            foreach (['upload', 'consult', 'partner_lab', 'ocr', 'system'] as $source) {
                VaultItem::factory()->create(['source' => $source, 'file_id' => null]);
            }
            VaultItem::factory()->create(['status' => 'hidden']);
            VaultItem::factory()->deleted()->create();
        });
        expect(VaultItem::query()->count())->toBe(14);
    });

    // WP-05 joined service_order_id (composite with person_id, 001900; CrossForeignKeysTest proves the person rule).
    it('refuses a made-up service order since WP-05 joined it (001900)', function (): void {
        schemaRefuses(fn () => VaultItem::factory()->create(['service_order_id' => vaultMissingId()]), 'vault_items_service_order_foreign');
    });

    it('refuses a made-up consult or prescription version since the lead joined the groups (001100)', function (): void {
        schemaRefuses(fn () => VaultItem::factory()->create(['consult_id' => vaultMissingId()]), 'vault_items_consult_id_foreign');
        schemaRefuses(fn () => VaultItem::factory()->create(['prescription_version_id' => vaultMissingId()]), 'vault_items_prescription_version_id_foreign');
    });

    it('keeps the person, the file and the uploader while an item points at them (RESTRICT)', function (): void {
        $item = VaultItem::factory()->create(['status' => 'hidden']);

        schemaRefuses(fn () => Person::query()->whereKey($item->person_id)->delete(), 'vault_items_person_id_foreign');
        schemaRefuses(fn () => DB::table('files')->where('id', $item->file_id)->delete(), 'vault_items_file_id_foreign');
        $staffItem = VaultItem::factory()->create(['uploaded_by' => User::factory()->kind('staff')]);
        schemaRefuses(fn () => User::query()->whereKey($staffItem->uploaded_by)->delete(), 'vault_items_uploaded_by_foreign');
    });
});

describe('upload_sessions', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => UploadSession::factory()->create($values), $constraint);
    })->with([
        'status' => [['status' => 'uploading'], 'upload_sessions_status_check'],
        'empty original' => [['original_size_bytes' => 0], 'upload_sessions_original_size_bytes_check'],
        'zero target' => [['target_bytes' => 0], 'upload_sessions_target_bytes_check'],
        'refused without a reason' => [['status' => 'refused', 'refuse_reason' => null], 'upload_sessions_refuse_reason_check'],
        'confirmed without its item' => [['status' => 'confirmed', 'vault_item_id' => null], 'upload_sessions_confirmed_check'],
        'missing person' => [['person_id' => vaultMissingId()], 'upload_sessions_person_id_foreign'],
        'missing reduced file' => [['reduced_file_id' => vaultMissingId()], 'upload_sessions_reduced_file_id_foreign'],
        'missing vault item' => [['vault_item_id' => vaultMissingId()], 'upload_sessions_vault_item_id_foreign'],
    ]);

    it('accepts a reduced, a refused and a confirmed session', function (): void {
        schemaAccepts(function (): void {
            UploadSession::factory()->create(['status' => 'reduced', 'reduced_file_id' => VaultItemFactory::sampleFileId()]);
            UploadSession::factory()->create(['status' => 'refused', 'refuse_reason' => 'File is not a PDF or image']);
            UploadSession::factory()->create(['status' => 'confirmed', 'vault_item_id' => VaultItem::factory()]);
            foreach (['abandoned', 'expired'] as $status) {
                UploadSession::factory()->create(['status' => $status]);
            }
        });
        expect(UploadSession::query()->count())->toBe(5);
    });

    it('confirms one session into one vault item', function (): void {
        $session = UploadSession::factory()->create(['status' => 'confirmed', 'vault_item_id' => VaultItem::factory()]);

        schemaRefuses(fn () => UploadSession::factory()->create([
            'status' => 'confirmed', 'vault_item_id' => $session->vault_item_id,
        ]), 'upload_sessions_vault_item_id_unique');
    });

    it('goes with its user (CASCADE) but keeps the person and the vault item (RESTRICT)', function (): void {
        $staff = User::factory()->kind('staff')->create();
        $session = UploadSession::factory()->create([
            'user_id' => $staff->id, 'status' => 'confirmed', 'vault_item_id' => VaultItem::factory(),
        ]);

        schemaRefuses(fn () => Person::query()->whereKey($session->person_id)->delete(), 'upload_sessions_person_id_foreign');
        schemaRefuses(fn () => VaultItem::query()->whereKey($session->vault_item_id)->delete(), 'upload_sessions_vault_item_id_foreign');

        User::query()->whereKey($staff->id)->delete();

        expect(UploadSession::query()->whereKey($session->id)->exists())->toBeFalse();
    });
});

describe('timeline_entries', function (): void {
    it('refuses a kind outside the spec list and accepts every spec kind', function (): void {
        schemaRefuses(fn () => TimelineEntry::factory()->create(['kind' => 'payment']), 'timeline_entries_kind_check');
        schemaAccepts(function (): void {
            foreach (['consult', 'prescription', 'report', 'lab_order', 'observation', 'vaccination', 'note'] as $kind) {
                TimelineEntry::factory()->create(['kind' => $kind]);
            }
        });
    });

    it('keeps one timeline row per source record (ref_type, ref_id)', function (): void {
        $entry = TimelineEntry::factory()->create();

        schemaRefuses(fn () => TimelineEntry::factory()->create([
            'person_id' => $entry->person_id, 'ref_type' => $entry->ref_type, 'ref_id' => $entry->ref_id,
        ]), 'timeline_entries_ref_type_ref_id_unique');
        schemaAccepts(fn () => TimelineEntry::factory()->create([
            'person_id' => $entry->person_id, 'ref_type' => 'observation', 'ref_id' => $entry->ref_id,
        ]));
    });

    it('takes any uuid in the polymorphic ref_id (no FK, plan-WP-04 decision 3)', function (): void {
        schemaAccepts(fn () => TimelineEntry::factory()->create(['ref_type' => 'consult', 'ref_id' => vaultMissingId()]));
    });

    it('goes with its person (CASCADE, as spec/02 says)', function (): void {
        $person = Person::factory()->create();
        $entries = TimelineEntry::factory()->count(2)->create([
            'person_id' => $person->id, 'ref_type' => 'consult', 'ref_id' => fn () => vaultMissingId(),
        ]);

        Person::query()->whereKey($person->id)->delete();

        expect(TimelineEntry::query()->whereKey($entries->modelKeys())->exists())->toBeFalse();
    });
});

describe('observations', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Observation::factory()->create($values), $constraint);
    })->with([
        'no value at all' => [['value_num' => null, 'value_text' => null], 'observations_value_check'],
        'source' => [['source' => 'guess'], 'observations_source_check'],
        'range upside down' => [['ref_low' => '5.1', 'ref_high' => '3.5'], 'observations_ref_range_check'],
        'more than 10 digits before the point' => [['value_num' => '12345678901'], 'numeric field overflow'],
        'missing person' => [['person_id' => vaultMissingId()], 'observations_person_id_foreign'],
        'missing vault item' => [['vault_item_id' => vaultMissingId()], 'observations_vault_item_id_foreign'],
        'missing entered_by' => [['entered_by' => vaultMissingId()], 'observations_entered_by_foreign'],
    ]);

    it('accepts a text-only value, a number without a range and every spec source', function (): void {
        schemaAccepts(function (): void {
            Observation::factory()->create(['value_num' => null, 'value_text' => 'Positive', 'unit' => null]);
            Observation::factory()->create(['ref_low' => null, 'ref_high' => null]);
            foreach (['report', 'wellness', 'partner_lab', 'ocr', 'doctor'] as $source) {
                Observation::factory()->create(['source' => $source]);
            }
        });
        expect(Observation::query()->count())->toBe(7);
    });

    it('stores lab values as exact numerics (plan-WP-04 decision 11), read back as decimal strings', function (): void {
        $small = Observation::factory()->create(['value_num' => '0.0001']);
        $large = Observation::factory()->create(['value_num' => '9999999999.9999']);

        expect($small->fresh()?->value_num)->toBe('0.0001')
            ->and($large->fresh()?->value_num)->toBe('9999999999.9999')
            ->and(DB::table('observations')->where('id', $small->id)->value('value_num'))->toBe('0.0001');
    });

    it('keeps the person, the vault item and the user who entered it (RESTRICT)', function (): void {
        $observation = Observation::factory()->create(['vault_item_id' => VaultItem::factory()]);

        schemaRefuses(fn () => VaultItem::query()->whereKey($observation->vault_item_id)->delete(), 'observations_vault_item_id_foreign');
        $plain = Observation::factory()->create();
        schemaRefuses(fn () => Person::query()->whereKey($plain->person_id)->delete(), 'observations_person_id_foreign');
        $byStaff = Observation::factory()->create(['entered_by' => User::factory()->kind('staff')]);
        schemaRefuses(fn () => User::query()->whereKey($byStaff->entered_by)->delete(), 'observations_entered_by_foreign');
    });
});

describe('critical_value_rules', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CriticalValueRule::factory()->create($values), $constraint);
    })->with([
        'no limit at all' => [['low_critical' => null, 'high_critical' => null], 'critical_value_rules_limits_check'],
        'limits upside down' => [['low_critical' => '6.5', 'high_critical' => '2.5'], 'critical_value_rules_limits_order_check'],
        'limits equal' => [['low_critical' => '5', 'high_critical' => '5'], 'critical_value_rules_limits_order_check'],
        'missing rule set' => [['rule_set_id' => vaultMissingId()], 'critical_value_rules_rule_set_id_foreign'],
    ]);

    it('accepts a low limit only, a high limit only, and decimal limits', function (): void {
        schemaAccepts(function (): void {
            CriticalValueRule::factory()->create(['high_critical' => null]);
            CriticalValueRule::factory()->create(['low_critical' => null, 'code' => 'glucose', 'unit' => 'mmol/L']);
        });
        $rule = CriticalValueRule::factory()->create(['low_critical' => '2.7500']);
        expect($rule->fresh()?->low_critical)->toBe('2.7500');
    });

    it('keeps one rule per code and unit inside a rule set', function (): void {
        $rule = CriticalValueRule::factory()->create();

        schemaRefuses(fn () => CriticalValueRule::factory()->create([
            'rule_set_id' => $rule->rule_set_id, 'code' => $rule->code, 'unit' => $rule->unit,
        ]), 'critical_value_rules_rule_set_id_code_unit_unique');
        schemaAccepts(fn () => CriticalValueRule::factory()->create(['rule_set_id' => $rule->rule_set_id, 'code' => 'glucose']));
    });

    it('lets a draft rule set take, change and lose entries', function (): void {
        $rule = CriticalValueRule::factory()->create();

        schemaAccepts(fn () => CriticalValueRule::factory()->create(['rule_set_id' => $rule->rule_set_id, 'code' => 'sodium']));
        schemaAccepts(fn () => $rule->update(['high_critical' => '6.8000']));
        schemaAccepts(fn () => $rule->delete());
        expect(CriticalValueRule::query()->where('rule_set_id', $rule->rule_set_id)->count())->toBe(1);
    });

    it('freezes the entries once the rule set leaves draft (plan-WP-04 decision 6)', function (string $status): void {
        $rule = CriticalValueRule::factory()->create();
        vaultMoveRuleSet($rule->rule_set_id, $status);

        schemaRefuses(fn () => CriticalValueRule::factory()->create(['rule_set_id' => $rule->rule_set_id, 'code' => 'sodium']), 'its entries are frozen');
        schemaRefuses(fn () => DB::table('critical_value_rules')->where('id', $rule->id)->update(['high_critical' => '7']), 'its entries are frozen');
        schemaRefuses(fn () => DB::table('critical_value_rules')->where('id', $rule->id)->delete(), 'its entries are frozen');
    })->with(['in_review', 'active', 'retired']);

    it('refuses moving an entry out of, or into, a frozen rule set', function (): void {
        $frozen = CriticalValueRule::factory()->create();
        vaultMoveRuleSet($frozen->rule_set_id, 'in_review');
        $draft = CriticalValueRule::factory()->create(['code' => 'sodium']);

        schemaRefuses(fn () => DB::table('critical_value_rules')->where('id', $frozen->id)
            ->update(['rule_set_id' => CriticalValueRuleFactory::sampleRuleSetId()]), 'its entries are frozen');
        schemaRefuses(fn () => DB::table('critical_value_rules')->where('id', $draft->id)
            ->update(['rule_set_id' => $frozen->rule_set_id]), 'its entries are frozen');
    });

    it('refuses an entry inside a rule set of another kind', function (): void {
        $dangerSigns = CriticalValueRuleFactory::sampleRuleSetId('danger_signs');
        $draft = CriticalValueRule::factory()->create();

        schemaRefuses(fn () => CriticalValueRule::factory()->create(['rule_set_id' => $dangerSigns]), 'is of kind danger_signs, not critical_values');
        schemaRefuses(fn () => DB::table('critical_value_rules')->where('id', $draft->id)
            ->update(['rule_set_id' => $dangerSigns]), 'is of kind danger_signs, not critical_values');
    });

    it('refuses changing the kind of a rule set that holds entries', function (): void {
        $rule = CriticalValueRule::factory()->create();

        schemaRefuses(fn () => DB::table('rule_sets')->where('id', $rule->rule_set_id)->update(['kind' => 'danger_signs']), 'kind cannot change while critical_value_rules holds its entries');
    });

    it('refuses TRUNCATE (plain: the FK from critical_alerts; CASCADE: the trigger)', function (): void {
        CriticalValueRule::factory()->create();

        schemaRefuses(fn () => DB::statement('TRUNCATE critical_value_rules'), 'cannot truncate a table referenced in a foreign key constraint');
        schemaRefuses(fn () => DB::statement('TRUNCATE critical_value_rules CASCADE'), 'append-only table critical_value_rules: TRUNCATE refused');
        expect(CriticalValueRule::query()->count())->toBe(1);
    });

    it('keeps a draft rule set while it holds entries (RESTRICT)', function (): void {
        $rule = CriticalValueRule::factory()->create();

        schemaRefuses(fn () => DB::table('rule_sets')->where('id', $rule->rule_set_id)->delete(), 'critical_value_rules_rule_set_id_foreign');
    });
});

describe('critical_alerts', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        $factory = CriticalAlert::factory();
        // Only a taken alert may have an outcome, so a wrong word is seen on a taken one.
        schemaRefuses(fn () => ($constraint === 'critical_alerts_outcome_check' ? $factory->taken() : $factory)->create($values), $constraint);
    })->with([
        'outcome' => [['outcome' => 'ignored', 'outcome_at' => '2026-12-13 10:00:00+00', 'outcome_by' => fn () => User::factory()], 'critical_alerts_outcome_check'],
        'escalation' => [['escalated_at' => '2026-12-13 10:00:00+00', 'escalation' => 'timeout'], 'critical_alerts_escalation_check'],
        'escalated without a reason' => [['escalated_at' => '2026-12-13 10:00:00+00', 'escalation' => null], 'critical_alerts_escalation_pair_check'],
        'a reason without escalating' => [['escalated_at' => null, 'escalation' => 'no_shift'], 'critical_alerts_escalation_pair_check'],
        'outcome before acknowledging' => [['outcome' => 'false_alarm', 'outcome_at' => '2026-12-13 10:00:00+00', 'outcome_by' => fn () => User::factory()], 'critical_alerts_outcome_ack_check'],
        'a note without an outcome' => [['outcome_note_enc' => 'Called twice'], 'critical_alerts_outcome_ack_check'],
        'missing observation' => [['observation_id' => vaultMissingId()], 'critical_alerts_observation_id_foreign'],
        'missing rule' => [['rule_id' => vaultMissingId()], 'critical_alerts_rule_id_foreign'],
        'missing duty shift' => [['duty_shift_id' => vaultMissingId()], 'critical_alerts_duty_shift_id_foreign'],
        'missing doctor' => [['assigned_doctor_id' => vaultMissingId()], 'critical_alerts_assigned_doctor_id_foreign'],
        'missing follow-up booking' => [['followup_booking_id' => vaultMissingId()], 'critical_alerts_followup_booking_id_foreign'],
    ]);

    it('accepts a handled alert with its shift and doctor, every outcome, and both escalations', function (): void {
        schemaAccepts(function (): void {
            CriticalAlert::factory()->handled()->create([
                'duty_shift_id' => DutyShift::factory(), 'assigned_doctor_id' => Doctor::factory(), 'doctor_chat_id' => DoctorChat::factory(),
            ]);
            foreach (['advised_emergency', 'false_alarm', 'other'] as $outcome) {
                CriticalAlert::factory()->handled()->create(['outcome' => $outcome]);
            }
            foreach (['no_shift', 'not_acknowledged'] as $escalation) {
                CriticalAlert::factory()->create(['escalated_at' => now(), 'escalation' => $escalation]);
            }
        });
        expect(CriticalAlert::query()->count())->toBe(6);
    });

    it('raises one alert per observation', function (): void {
        $alert = CriticalAlert::factory()->create();

        schemaRefuses(fn () => CriticalAlert::factory()->create(['observation_id' => $alert->observation_id]), 'critical_alerts_observation_id_unique');
    });

    it('keeps the observation, the rule, the shift and the doctor while an alert points at them (RESTRICT)', function (): void {
        $alert = CriticalAlert::factory()->create(['duty_shift_id' => DutyShift::factory(), 'assigned_doctor_id' => Doctor::factory()]);

        schemaRefuses(fn () => Observation::query()->whereKey($alert->observation_id)->delete(), 'critical_alerts_observation_id_foreign');
        // The rule set is still a draft, so the entry guard lets the delete through to the FK.
        // The alert's rule is in the active set (plan-WP-09 decision 16), so the entry guard speaks before the key.
        schemaRefuses(fn () => CriticalValueRule::query()->whereKey($alert->rule_id)->delete(), 'its entries are frozen');
        schemaRefuses(fn () => DutyShift::query()->whereKey($alert->duty_shift_id)->delete(), 'critical_alerts_duty_shift_id_foreign');
        schemaRefuses(fn () => Doctor::query()->whereKey($alert->assigned_doctor_id)->delete(), 'critical_alerts_assigned_doctor_id_foreign');
    });

    it('names only a follow-up booking that names the alert back (review item R9)', function (): void {
        $alert = CriticalAlert::factory()->create();
        $other = CriticalAlert::factory()->create();
        $plain = Booking::factory()->instant()->create();
        $forOther = Booking::factory()->instant()->create(['kind' => 'alert_followup', 'critical_alert_id' => $other->id]);
        $own = Booking::factory()->instant()->create(['kind' => 'alert_followup', 'critical_alert_id' => $alert->id]);

        schemaRefuses(fn () => $alert->update(['followup_booking_id' => $plain->id]), 'critical_alerts_followup_booking_id_foreign');
        schemaRefuses(fn () => $alert->update(['followup_booking_id' => $forOther->id]), 'critical_alerts_followup_booking_id_foreign');
        schemaAccepts(fn () => $alert->update(['followup_booking_id' => $own->id]));
        expect($alert->fresh()?->followup_booking_id)->toBe($own->id);
    });

    it('refuses the booking letting go of the alert while the alert names it, and keeps the booking (RESTRICT)', function (): void {
        $alert = CriticalAlert::factory()->create();
        $booking = Booking::factory()->instant()->create(['kind' => 'alert_followup', 'critical_alert_id' => $alert->id]);
        $alert->update(['followup_booking_id' => $booking->id]);
        $other = CriticalAlert::factory()->create();

        schemaRefuses(fn () => $booking->update(['critical_alert_id' => $other->id]), 'critical_alerts_followup_booking_id_foreign');
        schemaRefuses(fn () => Booking::query()->whereKey($booking->id)->delete(), 'critical_alerts_followup_booking_id_foreign');
    });

    it('stores the outcome note as ciphertext and reads it back plain through the model (RT-20)', function (): void {
        $alert = CriticalAlert::factory()->handled('Patient on the way to the emergency room')->create();
        $raw = DB::table('critical_alerts')->where('id', $alert->id)->value('outcome_note_enc');

        expect($raw)->toBeString()
            ->and($raw)->not->toContain('emergency room')
            ->and($alert->fresh()?->outcome_note_enc)->toBe('Patient on the way to the emergency room');
    });
});
