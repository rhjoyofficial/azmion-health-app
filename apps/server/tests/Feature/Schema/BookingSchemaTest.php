<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingStatusHistory;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\IntakeFormTemplate;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Vault\Models\CriticalAlert;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * M04 Find and book (spec/02 section 5, plan-WP-03 step 7): what the database itself refuses.
 * The two-connection race on one slot (guard 2 under real commits) is in ConcurrencyTest.
 */

/** A uuid that matches no row. */
function bookingMakeMissingId(): string
{
    return (string) Str::uuid7();
}

/** A second booking on the slot of $first, in $status. */
function bookingMakeOnSameSlot(Booking $first, string $status): Booking
{
    return Booking::factory()->create(['slot_id' => $first->slot_id, 'status' => $status]);
}

/** Writes the status past the model: these tests ask the database, not the state machine of WP-12. */
function bookingMakeStatus(Booking $booking, string $status): int
{
    return DB::table('bookings')->where('id', $booking->id)->update(['status' => $status]);
}

describe('bookings', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Booking::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'walk_in'], 'bookings_kind_check'],
        'mode' => [['mode' => 'chat'], 'bookings_mode_check'],
        'label' => [['label' => 'second'], 'bookings_label_check'],
        'status' => [['status' => 'paid'], 'bookings_status_check'],
        'negative fee' => [['fee_taka' => -1], 'bookings_fee_taka_check'],
        // plan-WP-12: only instant and alert follow-up have no time; this rule of 012000 sorts before bookings_scheduled_slot_check.
        'scheduled without a slot' => [['slot_id' => null], 'bookings_kind_slot_check'],
        'alert follow-up without its alert' => [['kind' => 'alert_followup', 'critical_alert_id' => null], 'bookings_alert_followup_check'],
    ]);

    it('accepts the edges of the rules', function (): void {
        schemaAccepts(fn () => Booking::factory()->create(['fee_taka' => 0]));
        schemaAccepts(fn () => Booking::factory()->instant()->create());
        schemaAccepts(fn () => Booking::factory()->instant()->create([
            'kind' => 'alert_followup', 'mode' => 'audio', 'status' => 'assigned', 'critical_alert_id' => CriticalAlert::factory(),
        ]));
        // A follow-up needs a time since WP-12 (bookings_kind_slot_check).
        schemaAccepts(fn () => Booking::factory()->create(['kind' => 'follow_up', 'label' => 'bmdc_follow_up']));
    });

    it('keeps booking numbers unique', function (): void {
        $booking = Booking::factory()->create();

        schemaRefuses(fn () => Booking::factory()->create(['number' => $booking->number]), 'bookings_number_unique');
    });

    it('refuses a second live booking on one slot (double-booking guard 2)', function (string $firstStatus, string $secondStatus): void {
        $first = Booking::factory()->create(['status' => $firstStatus]);

        schemaRefuses(fn () => bookingMakeOnSameSlot($first, $secondStatus), 'bookings_one_live_per_slot_unique');
    })->with([
        ['pending_payment', 'pending_payment'],
        ['pending_payment', 'confirmed'],
        ['confirmed', 'pending_payment'],
        ['in_call', 'confirmed'],
        ['completed', 'pending_payment'],
    ]);

    it('frees the slot once the live booking is cancelled or expired', function (string $endStatus): void {
        $first = Booking::factory()->create();

        bookingMakeStatus($first, $endStatus);

        schemaAccepts(fn () => bookingMakeOnSameSlot($first, 'pending_payment'));
    })->with(['cancelled', 'expired']);

    it('allows any number of ended bookings next to the one live booking on a slot', function (): void {
        $first = Booking::factory()->create(['status' => 'cancelled']);

        schemaAccepts(function () use ($first): void {
            foreach (['expired', 'no_show_patient', 'no_show_doctor', 'rescheduled', 'cancelled'] as $status) {
                bookingMakeOnSameSlot($first, $status);
            }
            bookingMakeOnSameSlot($first, 'confirmed');
        });
        expect(Booking::query()->where('slot_id', $first->slot_id)->count())->toBe(7);
    });

    it('refuses bringing an ended booking back to life while another live one holds the slot', function (): void {
        $old = Booking::factory()->create(['status' => 'expired']);
        bookingMakeOnSameSlot($old, 'confirmed');

        schemaRefuses(fn () => bookingMakeStatus($old, 'confirmed'), 'bookings_one_live_per_slot_unique');
    });

    it('lets many instant bookings wait without a slot', function (): void {
        schemaAccepts(fn () => Booking::factory()->instant()->count(3)->create());
    });

    it('keeps the slot, person, doctor and speciality while a booking points at them (RESTRICT)', function (): void {
        $booking = Booking::factory()->create(['status' => 'cancelled']);

        schemaRefuses(fn () => Slot::query()->whereKey($booking->slot_id)->delete(), 'bookings_slot_id_foreign');
        schemaRefuses(fn () => Person::query()->whereKey($booking->person_id)->delete(), 'bookings_person_id_foreign');
        // An assigned instant booking: no slot, so only the booking holds the doctor.
        $instant = Booking::factory()->instant()->create(['status' => 'assigned', 'doctor_id' => Doctor::factory()]);
        schemaRefuses(fn () => Doctor::query()->whereKey($instant->doctor_id)->delete(), 'bookings_doctor_id_foreign');
        schemaRefuses(fn () => Speciality::query()->whereKey($booking->speciality_id)->delete(), 'bookings_speciality_id_foreign');
    });

    it('points rescheduled_from_id and danger_check_id only at real rows', function (): void {
        $old = Booking::factory()->create(['status' => 'rescheduled']);
        $check = DangerSignCheck::factory()->create();

        schemaRefuses(fn () => Booking::factory()->create(['rescheduled_from_id' => bookingMakeMissingId()]), 'bookings_rescheduled_from_id_foreign');
        schemaRefuses(fn () => Booking::factory()->create(['danger_check_id' => bookingMakeMissingId()]), 'bookings_danger_check_id_foreign');
        schemaAccepts(fn () => Booking::factory()->create(['rescheduled_from_id' => $old->id, 'danger_check_id' => $check->id]));
        schemaRefuses(fn () => DangerSignCheck::query()->whereKey($check->id)->delete(), 'bookings_danger_check_id_foreign');
    });

    // upazila_id was joined to areas in 2026_12_14_001200 (AreasSchemaTest proves the FK and the level rule).
    // entitlement_usage_id was joined in 2026_12_14_001900 (deferred composite FK, CrossForeignKeysTest).
    it('takes any uuid in cancelled_by (plan-WP-03 decision 1)', function (): void {
        schemaAccepts(fn () => Booking::factory()->create(['cancelled_by' => bookingMakeMissingId()]));
    });

    it('refuses a made-up checkout, parent consult or critical alert since WP-04 joined them (001100)', function (): void {
        schemaRefuses(fn () => Booking::factory()->create(['checkout_id' => bookingMakeMissingId()]), 'bookings_checkout_id_foreign');
        schemaRefuses(fn () => Booking::factory()->create(['parent_consult_id' => bookingMakeMissingId()]), 'bookings_parent_consult_id_foreign');
        schemaRefuses(fn () => Booking::factory()->create(['critical_alert_id' => bookingMakeMissingId()]), 'bookings_critical_alert_id_foreign');
    });
});

describe('slots.booking_id', function (): void {
    it('points only at a real booking', function (): void {
        // Only a taken slot names a booking (plan-WP-11 R10, F3).
        $slot = Slot::factory()->held()->create();

        schemaRefuses(fn () => $slot->update(['booking_id' => bookingMakeMissingId()]), 'slots_booking_id_foreign');
    });

    it('is cleared, not the slot removed, when its booking goes (SET NULL)', function (): void {
        $booking = Booking::factory()->create(['status' => 'cancelled']);
        $slot = Slot::query()->findOrFail($booking->slot_id);
        Slot::query()->whereKey($slot->id)->update(['status' => 'held', 'hold_expires_at' => DB::raw("now() + interval '10 minutes'"), 'booking_id' => $booking->id]);

        Booking::query()->whereKey($booking->id)->delete();

        expect($slot->fresh()?->booking_id)->toBeNull();
    });
});

describe('booking_status_history', function (): void {
    it('is append-only: UPDATE, DELETE and TRUNCATE are refused by the database', function (): void {
        $row = BookingStatusHistory::factory()->create();

        schemaRefuses(fn () => DB::table('booking_status_history')->where('id', $row->id)->update(['to_status' => 'confirmed']), 'append-only table booking_status_history');
        schemaRefuses(fn () => DB::table('booking_status_history')->where('id', $row->id)->delete(), 'append-only table booking_status_history');
        schemaRefuses(fn () => DB::statement('TRUNCATE booking_status_history'), 'append-only table booking_status_history');
    });

    it('makes a booking with history undeletable: the CASCADE meets the append-only trigger', function (): void {
        $row = BookingStatusHistory::factory()->create();

        schemaRefuses(fn () => Booking::query()->whereKey($row->booking_id)->delete(), 'append-only table booking_status_history');
    });
});

describe('queue_entries', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => QueueEntry::factory()->create($values), $constraint);
    })->with([
        'status' => [['status' => 'served'], 'queue_entries_status_check'],
        'assigned_how' => [['assigned_how' => 'auto'], 'queue_entries_assigned_how_check'],
        'offered without an expiry' => [['status' => 'offered', 'offer_expires_at' => null], 'queue_entries_offer_expiry_check'],
        'missing duty shift' => [['duty_shift_id' => bookingMakeMissingId()], 'queue_entries_duty_shift_id_foreign'],
    ]);

    it('accepts an offer with its expiry and a supervisor assignment', function (): void {
        $doctor = Doctor::factory()->create();

        schemaAccepts(fn () => QueueEntry::factory()->create([
            'status' => 'offered', 'offered_doctor_id' => $doctor->id, 'offer_expires_at' => CarbonImmutable::now()->addSeconds(45),
        ]));
        schemaAccepts(fn () => QueueEntry::factory()->create([
            'status' => 'assigned', 'assigned_doctor_id' => $doctor->id, 'assigned_at' => CarbonImmutable::now(), 'assigned_how' => 'supervisor',
        ]));
    });

    it('allows one queue entry per booking', function (): void {
        $entry = QueueEntry::factory()->create();

        schemaRefuses(fn () => QueueEntry::factory()->create(['booking_id' => $entry->booking_id]), 'queue_entries_booking_id_unique');
    });

    it('starts with no declined doctors and keeps the list as uuids', function (): void {
        $booking = Booking::factory()->instant()->create();
        DB::table('queue_entries')->insert([
            'booking_id' => $booking->id, 'speciality_id' => $booking->speciality_id, 'entered_at' => now(),
            'status' => 'waiting', 'max_wait_until' => now()->addMinutes(15),
        ]);
        $declined = [(string) Str::uuid7(), (string) Str::uuid7()];
        $entry = QueueEntry::factory()->create(['declined_doctor_ids' => $declined]);

        expect(QueueEntry::query()->where('booking_id', $booking->id)->firstOrFail()->declined_doctor_ids)->toBe([])
            ->and($entry->fresh()?->declined_doctor_ids)->toBe($declined);
        schemaRefuses(fn () => QueueEntry::factory()->create(['declined_doctor_ids' => ['not-a-uuid']]), 'invalid input syntax for type uuid');
        schemaRefuses(fn () => QueueEntry::factory()->create(['declined_doctor_ids' => null]), 'declined_doctor_ids');
    });

    it('goes with its booking (CASCADE)', function (): void {
        $entry = QueueEntry::factory()->create();

        Booking::query()->whereKey($entry->booking_id)->delete();

        expect(QueueEntry::query()->whereKey($entry->id)->exists())->toBeFalse();
    });
});

describe('assist_sessions', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AssistSession::factory()->create($values), $constraint);
    })->with([
        'opened_by' => [['opened_by' => 'phone_call'], 'assist_sessions_opened_by_check'],
        'status' => [['status' => 'paused'], 'assist_sessions_status_check'],
        'lookup without a verified code' => [['opened_by' => 'lookup_code', 'code_verified_at' => null], 'assist_sessions_code_verified_check'],
    ]);

    it('opens without a code when the patient registers in person', function (): void {
        schemaAccepts(fn () => AssistSession::factory()->registeredHere()->create());
    });

    it('allows one open session per health worker and person, and any number of ended ones', function (): void {
        $open = AssistSession::factory()->create();
        $pair = ['health_worker_user_id' => $open->health_worker_user_id, 'person_id' => $open->person_id];

        schemaRefuses(fn () => AssistSession::factory()->create($pair), 'assist_sessions_one_open_unique');
        schemaAccepts(fn () => AssistSession::factory()->closed()->count(2)->create($pair));
        schemaAccepts(fn () => AssistSession::factory()->create(['health_worker_user_id' => $open->health_worker_user_id]));

        $open->update(['status' => 'expired', 'closed_at' => now(), 'closed_by' => 'time']);
        schemaAccepts(fn () => AssistSession::factory()->create($pair));
    });
});

describe('intake_form_templates and intake_forms', function (): void {
    it('refuses a template status outside the list', function (): void {
        schemaRefuses(fn () => IntakeFormTemplate::factory()->create(['status' => 'live']), 'intake_form_templates_status_check');
    });

    it('allows one template per speciality and version', function (): void {
        $template = IntakeFormTemplate::factory()->create();

        schemaRefuses(fn () => IntakeFormTemplate::factory()->create(['speciality_id' => $template->speciality_id]), 'intake_form_templates_speciality_version_unique');
        // One published template per speciality since WP-12: the next version starts as a draft.
        schemaAccepts(fn () => IntakeFormTemplate::factory()->create(['speciality_id' => $template->speciality_id, 'version' => 2, 'status' => 'draft']));
    });

    it('refuses two templates for every speciality with the same version (NULLS NOT DISTINCT)', function (): void {
        IntakeFormTemplate::factory()->forEverySpeciality()->create();

        schemaRefuses(fn () => IntakeFormTemplate::factory()->forEverySpeciality()->create(), 'intake_form_templates_speciality_version_unique');
        schemaAccepts(fn () => IntakeFormTemplate::factory()->forEverySpeciality()->create(['version' => 2, 'status' => 'draft']));
        schemaAccepts(fn () => IntakeFormTemplate::factory()->create(['version' => 1]));
    });

    it('allows one intake form per booking and keeps the answers encrypted', function (): void {
        $form = IntakeForm::factory()->create(['answers_enc' => ['q1' => 'Chest pain since morning']]);
        $raw = DB::table('intake_forms')->where('id', $form->id)->value('answers_enc');

        expect($raw)->not->toContain('Chest pain')
            ->and($form->fresh()?->answers_enc)->toBe(['q1' => 'Chest pain since morning']);
        schemaRefuses(fn () => IntakeForm::factory()->create(['booking_id' => $form->booking_id]), 'intake_forms_booking_id_unique');
    });

    it('goes with its booking (CASCADE) and keeps its template (RESTRICT)', function (): void {
        // A published template cannot be deleted at all since WP-12, so the foreign key is asked with a draft.
        $form = IntakeForm::factory()->create(['template_id' => IntakeFormTemplate::factory()->create(['status' => 'draft'])->id]);

        schemaRefuses(fn () => IntakeFormTemplate::query()->whereKey($form->template_id)->delete(), 'intake_forms_template_id_foreign');

        Booking::query()->whereKey($form->booking_id)->delete();
        expect(IntakeForm::query()->whereKey($form->id)->exists())->toBeFalse();
    });
});

describe('voice_notes', function (): void {
    it('refuses a length outside 1 to 600 seconds and accepts the edges', function (): void {
        schemaRefuses(fn () => VoiceNote::factory()->create(['duration_s' => 0]), 'voice_notes_duration_s_check');
        schemaRefuses(fn () => VoiceNote::factory()->create(['duration_s' => 601]), 'voice_notes_duration_s_check');
        schemaAccepts(fn () => VoiceNote::factory()->create(['duration_s' => 1]));
        schemaAccepts(fn () => VoiceNote::factory()->create(['duration_s' => 600]));
    });

    it('keeps the audio file while a voice note points at it (RESTRICT) and goes with its booking (CASCADE)', function (): void {
        $note = VoiceNote::factory()->create();

        schemaRefuses(fn () => DB::table('files')->where('id', $note->file_id)->delete(), 'voice_notes_file_id_foreign');

        Booking::query()->whereKey($note->booking_id)->delete();
        expect(VoiceNote::query()->whereKey($note->id)->exists())->toBeFalse();
    });
});

describe('danger_sign_checks', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => DangerSignCheck::factory()->create($values), $constraint);
    })->with([
        'context' => [['context' => 'pharmacy'], 'danger_sign_checks_context_check'],
        'outcome' => [['outcome' => 'unknown'], 'danger_sign_checks_outcome_check'],
        'continued_to' => [['continued_to' => 'hospital'], 'danger_sign_checks_continued_to_check'],
        'no ticked list' => [['ticked_sign_ids' => null], 'ticked_sign_ids'],
        'missing rule set' => [['rule_set_id' => bookingMakeMissingId()], 'danger_sign_checks_rule_set_id_foreign'],
    ]);

    it('keeps the ticked signs as uuids and allows no next step yet', function (): void {
        $check = DangerSignCheck::factory()->emergencyShown()->create();

        expect($check->fresh()?->ticked_sign_ids)->toBe($check->ticked_sign_ids)->toHaveCount(1);
        schemaAccepts(fn () => DangerSignCheck::factory()->create(['continued_to' => null]));
    });

    it('keeps the rule set version a check used, even a draft (RESTRICT)', function (): void {
        $check = DangerSignCheck::factory()->create();

        schemaRefuses(fn () => DB::table('rule_sets')->where('id', $check->rule_set_id)->delete(), 'danger_sign_checks_rule_set_id_foreign');
    });
});

describe('referrals', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Referral::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'transfer'], 'referrals_kind_check'],
        'status' => [['status' => 'accepted'], 'referrals_status_check'],
        'no target' => [['to_doctor_id' => null, 'to_speciality_id' => null], 'referrals_target_check'],
        'missing consent record' => [['consent_record_id' => bookingMakeMissingId()], 'referrals_consent_record_id_foreign'],
    ]);

    it('accepts a doctor alone as the target, with a consent record, and keeps the reason encrypted', function (): void {
        $referral = Referral::factory()->create([
            'kind' => 'second_opinion', 'to_doctor_id' => Doctor::factory(), 'to_speciality_id' => null,
            'consent_record_id' => ConsentRecord::factory(), 'reason_enc' => 'Second look at the MRI',
        ]);
        $raw = DB::table('referrals')->where('id', $referral->id)->value('reason_enc');

        expect($raw)->not->toContain('MRI')
            ->and($referral->fresh()?->reason_enc)->toBe('Second look at the MRI');
    });
});

describe('no_show_records', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => NoShowRecord::factory()->create($values), $constraint);
    })->with([
        'party' => [['party' => 'both'], 'no_show_records_party_check'],
        'negative fee' => [['fee_taka' => -1], 'no_show_records_fee_taka_check'],
        'missing journal entry' => [['journal_entry_id' => bookingMakeMissingId()], 'no_show_records_journal_entry_id_foreign'],
    ]);

    it('allows one record per booking and party', function (): void {
        $record = NoShowRecord::factory()->create();

        schemaRefuses(fn () => NoShowRecord::factory()->create(['booking_id' => $record->booking_id]), 'no_show_records_booking_id_party_unique');
        schemaAccepts(fn () => NoShowRecord::factory()->create(['booking_id' => $record->booking_id, 'party' => 'doctor', 'fee_taka' => 0]));
    });

    it('keeps the booking while a no-show record points at it (RESTRICT)', function (): void {
        $record = NoShowRecord::factory()->create();

        schemaRefuses(fn () => Booking::query()->whereKey($record->booking_id)->delete(), 'no_show_records_booking_id_foreign');
    });
});

it('lets the health worker and the booking login be plain users of the right kind (factories)', function (): void {
    $session = AssistSession::factory()->create();
    $booking = Booking::factory()->create();

    expect(User::query()->whereKey($session->health_worker_user_id)->value('account_kind'))->toBe('staff')
        ->and($booking->booked_by_user_id)->toBe(Person::query()->whereKey($booking->person_id)->value('user_id'))
        ->and($booking->doctor_id)->toBe(Slot::query()->whereKey($booking->slot_id)->value('doctor_id'));
});

describe('slot and booking always agree (verifier round 1)', function (): void {
    it('refuses a second slotted booking in any status that holds the slot, queue statuses included', function (string $firstStatus, string $secondStatus): void {
        $first = Booking::factory()->create(['status' => $firstStatus]);

        schemaRefuses(fn () => bookingMakeOnSameSlot($first, $secondStatus), 'bookings_one_live_per_slot_unique');
    })->with([
        ['confirmed', 'assigned'],
        ['confirmed', 'in_queue'],
        ['assigned', 'pending_payment'],
    ]);

    it('refuses a live booking on a void slot, keeps an ended one there as history', function (): void {
        $void = Slot::factory()->create(['status' => 'void']);

        schemaRefuses(fn () => Booking::factory()->create(['slot_id' => $void->id, 'status' => 'confirmed']), 'is void');
        schemaAccepts(fn () => Booking::factory()->create(['slot_id' => $void->id, 'status' => 'cancelled']));
    });

    it('refuses a booking whose doctor is not the doctor of its slot', function (): void {
        schemaRefuses(fn () => Booking::factory()->create(['doctor_id' => Doctor::factory()]), 'is not the doctor of slot');
        schemaRefuses(fn () => Booking::factory()->create(['doctor_id' => null]), 'is not the doctor of slot');
    });

    it('refuses voiding a slot that carries a live booking', function (): void {
        $booking = Booking::factory()->create(['status' => 'confirmed']);
        $slot = Slot::query()->findOrFail($booking->slot_id);

        schemaRefuses(fn () => $slot->update(['status' => 'void']), 'carries live booking');

        // The slot is held or booked under a live booking (WP-12), so it is released before it is withdrawn.
        bookingMakeStatus($booking, 'cancelled');
        schemaAccepts(function () use ($slot): void {
            $slot->update(['status' => 'open']);
            $slot->update(['status' => 'void']);
        });
    });

    it('refuses pointing a slot at a booking of another slot', function (): void {
        $booking = Booking::factory()->create();
        $other = Slot::factory()->create();

        schemaRefuses(fn () => $other->update(['booking_id' => $booking->id]), 'belongs to slot');
        schemaAccepts(fn () => Slot::query()->whereKey($booking->slot_id)->update(['status' => 'held', 'hold_expires_at' => DB::raw("now() + interval '10 minutes'"), 'booking_id' => $booking->id]));
    });
});

describe('slot and booking agreement from the slot side (verifier round 2)', function (): void {
    it('refuses changing the doctor or the times of a slot that carries a live booking', function (array $change): void {
        $booking = Booking::factory()->create(['status' => 'confirmed']);
        $slot = Slot::query()->findOrFail($booking->slot_id);
        if (($change['doctor_id'] ?? null) === 'other') {
            $change['doctor_id'] = Doctor::factory()->create()->id;
        }

        schemaRefuses(fn () => $slot->update($change), 'carries live booking');
    })->with([
        'doctor' => [['doctor_id' => 'other']],
        'times' => [['starts_at' => '2031-03-01 12:00:00+00', 'ends_at' => '2031-03-01 12:30:00+00']],
    ]);

    it('lets an open slot without bookings move', function (): void {
        $slot = Slot::factory()->create();

        schemaAccepts(fn () => $slot->update(['starts_at' => '2031-03-02 12:00:00+00', 'ends_at' => '2031-03-02 12:30:00+00']));
    });

    it('refuses a booking whose start is not the start of its slot', function (): void {
        $slot = Slot::factory()->create();

        schemaRefuses(fn () => Booking::factory()->create(['slot_id' => $slot->id, 'scheduled_start' => CarbonImmutable::parse($slot->starts_at)->addHour()]), 'does not start when slot');
    });

    it('refuses moving a booking away from a slot that still names it', function (?string $target): void {
        $booking = Booking::factory()->create(['kind' => 'follow_up']);
        Slot::query()->whereKey($booking->slot_id)->update(['status' => 'held', 'hold_expires_at' => DB::raw("now() + interval '10 minutes'"), 'booking_id' => $booking->id]);
        $newSlotId = $target === null ? null : Slot::factory()->create(['doctor_id' => $booking->doctor_id, 'starts_at' => '2031-04-01 09:00:00+00', 'ends_at' => '2031-04-01 09:30:00+00'])->id;
        $values = ['slot_id' => $newSlotId];
        if ($newSlotId !== null) {
            $values['scheduled_start'] = '2031-04-01 09:00:00+00';
        }

        schemaRefuses(fn () => $booking->update($values), 'still names booking');
    })->with(['another slot' => ['slot'], 'no slot' => [null]]);
});

describe('slots.booking_id from every write path (verifier round 3)', function (): void {
    it('refuses inserting a slot that names a booking of another slot', function (): void {
        $booking = Booking::factory()->create(['status' => 'confirmed']);

        schemaRefuses(fn () => Slot::factory()->create([
            'starts_at' => '2031-05-01 16:00:00+00', 'ends_at' => '2031-05-01 16:15:00+00', 'status' => 'booked', 'booking_id' => $booking->id,
        ]), 'slots_booking_id_foreign');
    });

    it('refuses opening a slot again while a live booking sits on it', function (): void {
        $booking = Booking::factory()->create(['status' => 'confirmed']);
        $slot = Slot::query()->findOrFail($booking->slot_id);
        $slot->update(['status' => 'booked', 'booking_id' => $booking->id]);

        schemaRefuses(fn () => $slot->update(['status' => 'open', 'booking_id' => null]), 'carries live booking');
    });
});
