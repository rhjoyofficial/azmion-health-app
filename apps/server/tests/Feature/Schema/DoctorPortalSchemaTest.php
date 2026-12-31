<?php

declare(strict_types=1);

use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\AiDraft;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\DoctorPortal\Models\DoctorFavourite;
use App\Modules\DoctorPortal\Models\DoctorTemplate;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Support\Models\SupportTask;
use Carbon\CarbonImmutable;
use Database\Factories\DoctorPortal\ConsultNoteFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * M10 Doctor portal (spec/02 section 11, plan-WP-05 group A): what the database itself refuses. Each data-driven
 * value breaks exactly one CHECK (PostgreSQL names the first by sort order, repo CLAUDE.md). The race of the
 * intervention's doctor rule runs on two connections that really commit (end of file).
 */

/** A uuid that matches no row. */
function portalMissingId(): string
{
    return (string) Str::uuid7();
}

/** A basket for this chat; the status is written past the money, which other tests look at. */
function portalBasket(DoctorChat $chat, string $status): string
{
    $id = Checkout::factory()->create(['person_id' => $chat->person_id, 'purpose_type' => 'doctor_chat', 'purpose_id' => $chat->id,
        'subtotal_taka' => $status === 'free' ? 0 : $chat->fee_taka, 'total_taka' => $status === 'free' ? 0 : $chat->fee_taka])->id;
    if ($status !== 'open') {
        DB::table('checkouts')->where('id', $id)->update(['status' => $status, 'money_paid_taka' => $status === 'paid' ? $chat->fee_taka : 0]);
    }

    return $id;
}

/** The ON DELETE rule of a foreign key: a = no action, r = restrict, c = cascade, n = set null. */
function portalDeleteRule(string $constraint): string
{
    return (string) DB::scalar('SELECT confdeltype FROM pg_constraint WHERE conname = ?', [$constraint]);
}

/** A booking intervention built from a named starting point, with $values on top. */
function portalIntervention(string $start, array $values = []): BookingIntervention
{
    $factory = match ($start) {
        'cancel' => BookingIntervention::factory(),
        'dearer' => BookingIntervention::factory()->pass(500, 700),
        'cheaper' => BookingIntervention::factory()->pass(700, 500),
        'reschedule' => BookingIntervention::factory()->reschedule(),
    };

    return $factory->create($values);
}

/** The checkout in which the patient pays a dearer pass now (its purpose is the intervention). */
function portalFeeDifferenceCheckout(BookingIntervention $intervention): Checkout
{
    return Checkout::factory()->create([
        'person_id' => Booking::query()->whereKey($intervention->booking_id)->value('person_id'),
        'purpose_type' => 'fee_difference',
        'purpose_id' => $intervention->id,
        'subtotal_taka' => 200,
        'total_taka' => 200,
    ]);
}

/** The wallet refund of a cheaper pass: it names the intervention as its cause (plan-WP-04 R7). */
function portalFeeDifferenceRefund(string $interventionId): Refund
{
    return Refund::factory()->create([
        'checkout_id' => Checkout::factory()->paid()->create(['subtotal_taka' => 500, 'wallet_used_taka' => 100, 'total_taka' => 400])->id,
        'payment_id' => null,
        'amount_taka' => 100,
        'cash_taka' => 0,
        'wallet_taka' => 100,
        'destination' => 'wallet',
        'reason_code' => 'fee_difference',
        'cause_ref' => $interventionId,
        'rule_snapshot' => ['rule' => 'cheaper_pass'],
    ]);
}

/** The columns a patient's acceptance of a dearer pass writes. */
function portalAccept(array $values = []): array
{
    return ['patient_decision' => 'accepted', 'decided_at' => CarbonImmutable::now(), ...$values];
}

describe('doctor_templates', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => DoctorTemplate::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'letter'], 'doctor_templates_kind_check'],
        'negative use count' => [['use_count' => -1], 'doctor_templates_use_count_check'],
        'missing doctor' => [['doctor_id' => portalMissingId()], 'doctor_templates_doctor_id_foreign'],
    ]);

    it('keeps one name per doctor and kind', function (): void {
        $first = DoctorTemplate::factory()->create();

        schemaRefuses(fn () => DoctorTemplate::factory()->create(['doctor_id' => $first->doctor_id, 'name' => $first->name]), 'doctor_templates_doctor_kind_name_unique');
        schemaAccepts(fn () => DoctorTemplate::factory()->create(['doctor_id' => $first->doctor_id, 'name' => $first->name, 'kind' => 'note']));
        schemaAccepts(fn () => DoctorTemplate::factory()->create(['name' => $first->name]));
    });

    it('goes with its doctor (CASCADE, spec)', function (): void {
        expect(portalDeleteRule('doctor_templates_doctor_id_foreign'))->toBe('c');
    });
});

describe('doctor_favourites', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => DoctorFavourite::factory()->create($values), $constraint);
    })->with([
        'timing kind' => [['default_timing_kind' => 'at_noon'], 'doctor_favourites_default_timing_kind_check'],
        'minutes 0' => [['default_timing_minutes' => 0], 'doctor_favourites_default_timing_minutes_check'],
        'minutes 241' => [['default_timing_minutes' => 241], 'doctor_favourites_default_timing_minutes_check'],
        'minutes with food' => [['default_timing_kind' => 'with_food', 'default_timing_minutes' => 30], 'doctor_favourites_default_timing_minutes_kind_check'],
        'minutes with no kind' => [['default_timing_kind' => null, 'default_timing_minutes' => 30], 'doctor_favourites_default_timing_minutes_kind_check'],
        'duration 0 days' => [['default_duration_days' => 0], 'doctor_favourites_default_duration_days_check'],
        'dose marks as words' => [['default_dose_marks' => 'morning and night'], 'doctor_favourites_default_dose_marks_check'],
        'two dose marks' => [['default_dose_marks' => '1-1'], 'doctor_favourites_default_dose_marks_check'],
        'a third of a tablet' => [['default_dose_marks' => '0.3-0-1'], 'doctor_favourites_default_dose_marks_check'],
        'missing medicine' => [['medicine_id' => portalMissingId()], 'doctor_favourites_medicine_id_foreign'],
        'missing doctor' => [['doctor_id' => portalMissingId()], 'doctor_favourites_doctor_id_foreign'],
    ]);

    it('accepts the edges: 1 and 240 minutes before or after food, half tablets, no timing at all', function (): void {
        schemaAccepts(fn () => DoctorFavourite::factory()->create(['default_timing_kind' => 'before_food', 'default_timing_minutes' => 1]));
        schemaAccepts(fn () => DoctorFavourite::factory()->create(['default_timing_kind' => 'after_food', 'default_timing_minutes' => 240]));
        schemaAccepts(fn () => DoctorFavourite::factory()->create(['default_dose_marks' => '0.5-0-1.5']));
        schemaAccepts(fn () => DoctorFavourite::factory()->create(['default_dose_marks' => '10-0-0']));
        schemaAccepts(fn () => DoctorFavourite::factory()->create(['default_timing_kind' => null, 'default_dose_marks' => null, 'default_duration_days' => null]));
    });

    it('keeps one favourite per doctor and medicine', function (): void {
        $first = DoctorFavourite::factory()->create();

        schemaRefuses(fn () => DoctorFavourite::factory()->create(['doctor_id' => $first->doctor_id, 'medicine_id' => $first->medicine_id]), 'doctor_favourites_doctor_medicine_unique');
        schemaAccepts(fn () => DoctorFavourite::factory()->create(['doctor_id' => $first->doctor_id]));
    });

    it('goes with its doctor but holds its medicine (CASCADE / RESTRICT, spec)', function (): void {
        $favourite = DoctorFavourite::factory()->create();

        expect(portalDeleteRule('doctor_favourites_doctor_id_foreign'))->toBe('c')
            ->and(portalDeleteRule('doctor_favourites_medicine_id_foreign'))->toBe('r');
        schemaRefuses(fn () => Medicine::query()->whereKey($favourite->medicine_id)->delete(), 'doctor_favourites_medicine_id_foreign');
    });
});

describe('doctor_chats: shape', function (): void {
    it('refuses values outside the spec rules', function (Closure $make, string $constraint): void {
        schemaRefuses($make, $constraint);
    })->with([
        'origin' => [fn () => DoctorChat::factory()->create(['origin' => 'sms']), 'doctor_chats_origin_check'],
        'status' => [fn () => DoctorChat::factory()->create(['status' => 'archived']), 'doctor_chats_status_check'],
        'report follow-up without its consult' => [fn () => DoctorChat::factory()->create(['origin' => 'report_followup']), 'doctor_chats_report_followup_check'],
        'negative fee' => [fn () => DoctorChat::factory()->withFee()->create(['fee_taka' => -1, 'status' => 'waiting']), 'doctor_chats_fee_taka_check'],
        'fee without a time to pay' => [fn () => DoctorChat::factory()->withFee()->create(['pay_by' => null]), 'doctor_chats_pay_by_check'],
        'free chat with a time to pay' => [fn () => DoctorChat::factory()->create(['pay_by' => CarbonImmutable::now()->addHour()]), 'doctor_chats_pay_by_check'],
        'missing person' => [fn () => DoctorChat::factory()->create(['person_id' => portalMissingId()]), 'doctor_chats_person_id_foreign'],
        'missing doctor' => [fn () => DoctorChat::factory()->create()->update(['status' => 'assigned', 'assigned_at' => CarbonImmutable::now(), 'assigned_doctor_id' => portalMissingId()]), 'doctor_chats_assigned_doctor_id_foreign'],
    ]);

    it('accepts a free chat, a chat with a fee, a report follow-up and a chat linked to an AI session; refuses a missing session', function (): void {
        schemaAccepts(fn () => DoctorChat::factory()->create());
        schemaAccepts(fn () => DoctorChat::factory()->withFee(150)->create());
        schemaAccepts(fn () => DoctorChat::factory()->reportFollowup()->create());
        // ai_chat_sessions belongs to the AI group: the FK is the lead's (2026_12_14_001900).
        $session = AiChatSession::factory()->create();
        schemaAccepts(fn () => DoctorChat::factory()->create(['ai_chat_session_id' => $session->id, 'person_id' => $session->person_id]));
        schemaRefuses(fn () => DoctorChat::factory()->create(['ai_chat_session_id' => portalMissingId()]), 'doctor_chats_ai_chat_session_id_foreign');
    });

    it('ties a report follow-up to a consult of the same patient (composite FK, decision 5)', function (): void {
        schemaRefuses(fn () => DoctorChat::factory()->create(['origin' => 'report_followup', 'consult_id' => Consult::factory()->create()->id]), 'doctor_chats_consult_person_foreign');
    });

    it('takes only a checkout whose purpose is this chat (composite FK, decision 5)', function (): void {
        $chat = DoctorChat::factory()->withFee()->create();
        $ofAnother = portalBasket(DoctorChat::factory()->withFee()->create(), 'paid');

        schemaRefuses(fn () => $chat->fresh()?->update(['status' => 'waiting', 'checkout_id' => $ofAnother]), 'doctor_chats_checkout_foreign');
    });

    it('needs the doctor and the time once assigned, and the answer time once answered', function (): void {
        $chat = DoctorChat::factory()->create();

        schemaRefuses(fn () => $chat->fresh()?->update(['status' => 'assigned', 'assigned_at' => CarbonImmutable::now()]), 'doctor_chats_assigned_check');
        schemaRefuses(fn () => $chat->fresh()?->update(['status' => 'assigned', 'assigned_doctor_id' => Doctor::factory()->create()->id]), 'doctor_chats_assigned_check');

        $chat->update(['status' => 'assigned', 'assigned_doctor_id' => Doctor::factory()->create()->id, 'assigned_at' => CarbonImmutable::now()]);
        schemaRefuses(fn () => $chat->fresh()?->update(['status' => 'answered']), 'doctor_chats_answered_check');
        schemaAccepts(fn () => $chat->fresh()?->update(['status' => 'answered', 'answered_at' => CarbonImmutable::now()]));
    });
});

describe('doctor_chats: status and frozen keys (RT-47)', function (): void {
    it('is born awaiting payment when it has a fee and waiting when it is free', function (Closure $make): void {
        schemaRefuses($make, 'a chat with a fee is created awaiting_payment, a free one waiting');
    })->with([
        'free chat awaiting payment' => [fn () => DoctorChat::factory()->create(['status' => 'awaiting_payment'])],
        'chat with a fee already waiting' => [fn () => DoctorChat::factory()->withFee()->create(['status' => 'waiting'])],
        'free chat born assigned' => [fn () => DoctorChat::factory()->create([
            'status' => 'assigned', 'assigned_doctor_id' => Doctor::factory()->create()->id, 'assigned_at' => CarbonImmutable::now()])],
        'free chat born closed' => [fn () => DoctorChat::factory()->create(['status' => 'closed'])],
    ]);

    it('is born without a basket, and gets one only in the step in which it is bought', function (): void {
        $id = (string) Str::uuid7();
        schemaRefuses(fn () => DoctorChat::factory()->withFee()->create(['id' => $id, 'checkout_id' => Checkout::factory()->create(['purpose_type' => 'doctor_chat', 'purpose_id' => $id])->id]),
            'gets its checkout when it is paid');
        $chat = DoctorChat::factory()->withFee()->create();
        $basket = portalBasket($chat, 'open');

        schemaRefuses(fn () => $chat->fresh()?->update(['checkout_id' => $basket]), 'person, origin, consult, fee and checkout never change');
        schemaRefuses(fn () => $chat->fresh()?->update(['checkout_id' => $basket, 'status' => 'expired']), 'person, origin, consult, fee and checkout never change');
        schemaRefuses(fn () => $chat->fresh()?->update(['status' => 'waiting']), 'has no checkout that paid it');
    });

    it('has one living basket', function (string $status): void {
        $chat = DoctorChat::factory()->withFee()->create();
        portalBasket($chat, $status);

        schemaRefuses(fn () => portalBasket($chat, 'open'), 'checkouts_one_living_chat_unique');
        if ($status === 'open') {
            DB::table('checkouts')->where('purpose_id', $chat->id)->update(['status' => 'expired']);
            schemaAccepts(fn () => portalBasket($chat, 'open'));
        }
    })->with(['open', 'awaiting_payment', 'paid', 'free']);

    it('reaches the doctor only after its checkout is paid', function (): void {
        $chat = DoctorChat::factory()->withFee(100)->create();
        $basket = portalBasket($chat, 'open');
        // The money is booked right after the chat moved, in the same transaction: so the database asks at its end.
        $move = function () use ($chat, $basket): void {
            $chat->fresh()?->update(['status' => 'waiting', 'checkout_id' => $basket]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        };

        schemaRefuses($move, "checkout {$basket} is open, not paid");
        schemaRefuses(fn () => $chat->fresh()?->update([
            'status' => 'assigned', 'assigned_doctor_id' => Doctor::factory()->create()->id, 'assigned_at' => CarbonImmutable::now()]), 'status may not move from awaiting_payment to assigned');

        Payment::factory()->paid()->create(['checkout_id' => $basket, 'amount_taka' => 100]);
        DB::table('checkouts')->where('id', $basket)->update(['status' => 'paid', 'money_paid_taka' => 100]);
        schemaAccepts($move);
    });

    it('lets an unpaid chat expire', function (): void {
        $chat = DoctorChat::factory()->withFee()->create();

        schemaAccepts(fn () => $chat->fresh()?->update(['status' => 'expired']));
    });

    it('never goes back to awaiting payment, and closed or expired is final', function (): void {
        $chat = DoctorChat::factory()->create();
        schemaRefuses(fn () => $chat->fresh()?->update(['status' => 'awaiting_payment']), 'status may not move from waiting to awaiting_payment');

        $chat->update(['status' => 'closed']);
        schemaRefuses(fn () => $chat->fresh()?->update(['status' => 'waiting']), 'status may not move from closed to waiting');

        $expired = DoctorChat::factory()->create();
        $expired->update(['status' => 'expired']);
        schemaRefuses(fn () => $expired->fresh()?->update([
            'status' => 'assigned', 'assigned_doctor_id' => Doctor::factory()->create()->id, 'assigned_at' => CarbonImmutable::now()]), 'status may not move from expired to assigned');
    });

    it('walks the whole way: waiting, assigned, answered, closed', function (): void {
        $chat = DoctorChat::factory()->create();

        schemaAccepts(function () use ($chat): void {
            $chat->update(['status' => 'assigned', 'assigned_doctor_id' => Doctor::factory()->create()->id, 'assigned_at' => CarbonImmutable::now()]);
            $chat->update(['status' => 'answered', 'answered_at' => CarbonImmutable::now()]);
            $chat->update(['status' => 'closed']);
        });
        expect($chat->fresh()?->status)->toBe('closed');
    });

    it('never changes its person, origin, consult, fee or checkout', function (string $column): void {
        $chat = DoctorChat::factory()->reportFollowup()->create();
        $paid = DoctorChat::factory()->withFee()->create();
        $paid->update(['status' => 'waiting', 'checkout_id' => portalBasket($paid, 'paid')]);
        [$row, $value] = match ($column) {
            'person_id' => [$chat, DoctorChat::factory()->reportFollowup()->create()->person_id],
            'origin' => [$chat, 'critical_alert'],
            'consult_id' => [$chat, null],
            'fee_taka' => [$paid, 200],
            'checkout_id' => [$paid, null],
        };

        schemaRefuses(fn () => $row->fresh()?->update([$column => $value]), 'person, origin, consult, fee and checkout never change');
    })->with(['person_id', 'origin', 'consult_id', 'fee_taka', 'checkout_id']);
});

describe('doctor_chat_messages', function (): void {
    it('refuses values outside the spec rules', function (Closure $make, string $constraint): void {
        schemaRefuses($make, $constraint);
    })->with([
        'sender side' => [fn () => DoctorChatMessage::factory()->create(['sender_side' => 'bot']), 'doctor_chat_messages_sender_side_check'],
        'doctor reply without a name' => [fn () => DoctorChatMessage::factory()->fromDoctor()->create(['doctor_name_snapshot' => null]), 'doctor_chat_messages_doctor_snapshot_check'],
        'doctor reply without a BMDC number' => [fn () => DoctorChatMessage::factory()->fromDoctor()->create(['bmdc_snapshot' => null]), 'doctor_chat_messages_doctor_snapshot_check'],
        'empty message' => [fn () => DoctorChatMessage::factory()->create(['body_enc' => null]), 'doctor_chat_messages_content_check'],
        'missing chat' => [fn () => DoctorChatMessage::factory()->create(['chat_id' => portalMissingId(), 'sender_user_id' => null]), 'doctor_chat_messages_chat_id_foreign'],
        'missing file' => [fn () => DoctorChatMessage::factory()->create(['file_id' => portalMissingId()]), 'doctor_chat_messages_file_id_foreign'],
        'missing sender' => [fn () => DoctorChatMessage::factory()->create(['sender_user_id' => portalMissingId()]), 'doctor_chat_messages_sender_user_id_foreign'],
    ]);

    it('accepts a doctor reply in own name, a file with no text, and a system line with no user', function (): void {
        schemaAccepts(fn () => DoctorChatMessage::factory()->fromDoctor()->create());
        schemaAccepts(fn () => DoctorChatMessage::factory()->withFile()->create());
        schemaAccepts(fn () => DoctorChatMessage::factory()->create(['sender_side' => 'system', 'sender_user_id' => null, 'body_enc' => 'Chat closed.']));
    });

    it('is append-only: UPDATE, DELETE and TRUNCATE refused', function (): void {
        $message = DoctorChatMessage::factory()->create();

        schemaRefuses(fn () => DB::table('doctor_chat_messages')->where('id', $message->id)->update(['sent_at' => CarbonImmutable::now()]), 'append-only table doctor_chat_messages: UPDATE refused');
        schemaRefuses(fn () => DB::table('doctor_chat_messages')->where('id', $message->id)->delete(), 'append-only table doctor_chat_messages: DELETE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE doctor_chat_messages'), 'append-only table doctor_chat_messages: TRUNCATE refused');
    });

    it('keeps a chat that has history (the CASCADE meets the append-only rule)', function (): void {
        $message = DoctorChatMessage::factory()->create();

        schemaRefuses(fn () => DB::table('doctor_chats')->where('id', $message->chat_id)->delete(), 'append-only table doctor_chat_messages: DELETE refused');
    });

    it('stores the body encrypted, and a removed user leaves the message (SET NULL, decision 4)', function (): void {
        $message = DoctorChatMessage::factory()->create(['body_enc' => 'Blood sugar 7.2']);

        expect(DB::table('doctor_chat_messages')->where('id', $message->id)->value('body_enc'))->not->toContain('7.2')
            ->and($message->fresh()?->body_enc)->toBe('Blood sugar 7.2')
            ->and(portalDeleteRule('doctor_chat_messages_sender_user_id_foreign'))->toBe('n')
            ->and(portalDeleteRule('doctor_chat_messages_chat_id_foreign'))->toBe('c');
    });
});

describe('consult_notes (decision 12)', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => ConsultNote::factory()->create($values), $constraint);
    })->with([
        'version 0' => [['version_no' => 0, 'amend_reason' => 'x'], 'consult_notes_version_no_check'],
        'amendment without a reason' => [['version_no' => 2], 'consult_notes_amend_reason_check'],
        'missing consult' => [['consult_id' => portalMissingId()], 'consult_notes_consult_id_foreign'],
    ]);

    it('is created unsigned, so every signature goes through the signing update', function (): void {
        $consult = Consult::factory()->create();

        schemaRefuses(fn () => ConsultNote::factory()->create([
            'consult_id' => $consult->id, 'signed_at' => CarbonImmutable::now(), 'signed_by_doctor_id' => $consult->doctor_id,
        ]), 'a note is created unsigned and signed by an update');
    });

    it('signs all or nothing, and only by the consult\'s own doctor', function (): void {
        $note = ConsultNote::factory()->create();

        schemaRefuses(fn () => $note->fresh()?->update(['signed_at' => CarbonImmutable::now()]), 'consult_notes_signature_check');
        schemaRefuses(fn () => $note->fresh()?->update(['signed_by_doctor_id' => ConsultNoteFactory::signature($note)['signed_by_doctor_id']]), 'consult_notes_signature_check');
        schemaRefuses(fn () => $note->fresh()?->update(['signed_at' => CarbonImmutable::now(), 'signed_by_doctor_id' => Doctor::factory()->create()->id]), 'consult_notes_signer_foreign');
        schemaRefuses(fn () => $note->fresh()?->update(['signed_at' => CarbonImmutable::now(), 'signed_by_doctor_id' => portalMissingId()]), 'consult_notes_signed_by_doctor_id_foreign');
        schemaAccepts(fn () => $note->fresh()?->update(ConsultNoteFactory::signature($note)));
    });

    it('freezes a signed note: every column refused', function (string $column, mixed $value): void {
        $note = ConsultNote::factory()->create();
        $note->update(ConsultNoteFactory::signature($note));
        $value = match ($value) {
            'other doctor' => Doctor::factory()->create()->id,
            'any uuid' => portalMissingId(),
            default => $value,
        };

        schemaRefuses(fn () => $note->fresh()?->update([$column => $value]), 'a signed note never changes');
    })->with([
        'subjective' => ['subjective_enc', 'Changed later'],
        'objective' => ['objective_enc', 'Changed later'],
        'assessment' => ['assessment_enc', 'Changed later'],
        'plan' => ['plan_enc', 'Changed later'],
        'signed time' => ['signed_at', CarbonImmutable::now()->addDay()],
        'unsigned again' => ['signed_at', null],
        'signer' => ['signed_by_doctor_id', 'other doctor'],
        'AI draft' => ['ai_draft_id', 'any uuid'],
        'amend reason' => ['amend_reason', 'added later'],
        'version number' => ['version_no', 5],
    ]);

    it('never deletes a signed note, and TRUNCATE is refused', function (): void {
        $note = ConsultNote::factory()->create();
        $note->update(ConsultNoteFactory::signature($note));

        schemaRefuses(fn () => DB::table('consult_notes')->where('id', $note->id)->delete(), 'a signed note is never deleted');
        schemaRefuses(fn () => DB::statement('TRUNCATE consult_notes'), 'consult_notes: TRUNCATE refused');
    });

    it('lets an unsigned note be edited or deleted, never moved to another consult or version', function (): void {
        $note = ConsultNote::factory()->create();

        // The draft must be of the same consult (composite FK of 2026_12_14_001900).
        $draft = AiDraft::factory()->forConsult()->create(['consult_id' => $note->consult_id]);
        schemaAccepts(fn () => $note->fresh()?->update(['assessment_enc' => 'Dengue fever', 'ai_draft_id' => $draft->id]));
        schemaRefuses(fn () => $note->fresh()?->update(['consult_id' => Consult::factory()->create()->id]), 'consult_id and version_no never change');
        schemaRefuses(fn () => $note->fresh()?->update(['version_no' => 2, 'amend_reason' => 'x']), 'consult_id and version_no never change');
        schemaAccepts(fn () => DB::table('consult_notes')->where('id', $note->id)->delete());
    });

    it('keeps one unsigned version per consult, and one row per version number', function (): void {
        $first = ConsultNote::factory()->create();
        $next = ['consult_id' => $first->consult_id, 'version_no' => 2, 'amend_reason' => 'Added the lab result'];

        schemaRefuses(fn () => ConsultNote::factory()->create($next), 'consult_notes_one_unsigned_unique');
        $first->update(ConsultNoteFactory::signature($first));
        schemaAccepts(fn () => ConsultNote::factory()->create($next));
        schemaRefuses(fn () => ConsultNote::factory()->create(['consult_id' => $first->consult_id, 'version_no' => 1]), 'consult_notes_consult_version_unique');
    });

    it('stores the four parts encrypted', function (): void {
        $note = ConsultNote::factory()->create(['assessment_enc' => 'Typhoid fever']);

        expect(DB::table('consult_notes')->where('id', $note->id)->value('assessment_enc'))->not->toContain('Typhoid')
            ->and($note->fresh()?->assessment_enc)->toBe('Typhoid fever');
    });
});

describe('booking_interventions: shape (decision 11)', function (): void {
    it('refuses values outside the rules', function (string $start, Closure $values, string $constraint): void {
        schemaRefuses(fn () => portalIntervention($start, $values()), $constraint);
    })->with([
        'action' => ['cancel', fn () => ['action' => 'swap'], 'booking_interventions_action_check'],
        'reason under 5 letters' => ['cancel', fn () => ['reason' => 'ill'], 'booking_interventions_reason_check'],
        'pass without a new doctor' => ['cheaper', fn () => ['new_doctor_id' => null], 'booking_interventions_pass_doctor_check'],
        'reschedule without a slot' => ['reschedule', fn () => ['new_slot_id' => null], 'booking_interventions_reschedule_slot_check'],
        'pass to the same doctor' => ['cheaper', fn () => ['new_doctor_id' => fn (array $a) => $a['doctor_id']], 'booking_interventions_new_doctor_check'],
        'negative old fee' => ['dearer', fn () => ['old_fee_taka' => -100, 'new_fee_taka' => 200, 'fee_difference_taka' => 300], 'booking_interventions_old_fee_taka_check'],
        'negative new fee' => ['cheaper', fn () => ['new_fee_taka' => -1, 'fee_difference_taka' => -701], 'booking_interventions_new_fee_taka_check'],
        'pass without the difference' => ['cheaper', fn () => ['fee_difference_taka' => null], 'booking_interventions_fee_difference_check'],
        'pass without the old fee' => ['cheaper', fn () => ['old_fee_taka' => null], 'booking_interventions_fee_difference_check'],
        'difference not new minus old' => ['dearer', fn () => ['fee_difference_taka' => 100], 'booking_interventions_fee_difference_check'],
        'fees on a cancel' => ['cancel', fn () => ['old_fee_taka' => 500], 'booking_interventions_fees_pass_only_check'],
        'decision outside the list' => ['cancel', fn () => ['patient_decision' => 'maybe'], 'booking_interventions_patient_decision_check'],
        'no decision on a cancel (NULL)' => ['cancel', fn () => ['patient_decision' => null], 'booking_interventions_patient_decision_kind_check'],
        'dearer pass marked not needed' => ['dearer', fn () => ['patient_decision' => 'not_needed', 'decision_due_at' => null], 'booking_interventions_patient_decision_kind_check'],
        'cheaper pass waiting for the patient' => ['cheaper', fn () => ['patient_decision' => 'pending', 'decision_due_at' => CarbonImmutable::now()->addMinutes(30)], 'booking_interventions_patient_decision_kind_check'],
        'cancel waiting for the patient' => ['cancel', fn () => ['patient_decision' => 'pending', 'decision_due_at' => CarbonImmutable::now()->addMinutes(30)], 'booking_interventions_patient_decision_kind_check'],
        'pending without a deadline' => ['dearer', fn () => ['decision_due_at' => null], 'booking_interventions_pending_check'],
        'pending but already decided' => ['dearer', fn () => ['decided_at' => CarbonImmutable::now()], 'booking_interventions_pending_check'],
        'settlement outside the list' => ['cheaper', fn () => ['settlement' => 'cash'], 'booking_interventions_settlement_check'],
        'settled while still pending' => ['dearer', fn () => ['settlement' => 'wallet'], 'booking_interventions_settlement_accepted_check'],
        'wallet credit without its refund' => ['cheaper', fn () => ['settlement' => 'wallet_credit'], 'booking_interventions_settlement_wallet_credit_check'],
        'missing support task' => ['cancel', fn () => ['support_task_id' => portalMissingId()], 'booking_interventions_support_task_id_foreign'],
        'missing new doctor' => ['cheaper', fn () => ['new_doctor_id' => portalMissingId()], 'booking_interventions_new_doctor_id_foreign'],
        'missing new slot' => ['reschedule', fn () => ['new_slot_id' => portalMissingId()], 'booking_interventions_new_slot_id_foreign'],
        'missing new booking' => ['cancel', fn () => ['new_booking_id' => portalMissingId()], 'booking_interventions_new_booking_id_foreign'],
    ]);

    it('refuses a missing booking with the FK name', function (): void {
        schemaRefuses(fn () => BookingIntervention::factory()->create([
            'booking_id' => portalMissingId(),
            'doctor_id' => Doctor::factory()->create()->id,
            'support_task_id' => SupportTask::factory()->create()->id,
        ]), 'booking_interventions_booking_id_foreign');
    });

    it('accepts a cancel, a same-price pass, a dearer pass waiting, and a reschedule', function (): void {
        schemaAccepts(fn () => portalIntervention('cancel'));
        schemaAccepts(fn () => BookingIntervention::factory()->pass(500, 500)->create());
        schemaAccepts(fn () => portalIntervention('dearer'));
        schemaAccepts(fn () => portalIntervention('reschedule'));
        // patient_dues and notifications: plain uuids here (the lead's 001900 joins patient_dues; notifications is
        // partitioned, no FK by design).
        schemaAccepts(fn () => portalIntervention('cancel', ['notification_id' => portalMissingId()]));
    });

    it('places a reschedule slot after every slot the doctor already has', function (): void {
        // The doctor is busy for the whole window a default factory slot can land in (1 to 14 days ahead), so a
        // random time always meets it. On CI a random time met the booking's own slot once (PR #9, 13 Dec).
        $doctor = Doctor::factory()->create();
        $booked = Slot::factory()->at(CarbonImmutable::now()->addDays(60)->setTime(9, 0))->create(['doctor_id' => $doctor->id]);
        Slot::factory()->at(CarbonImmutable::now(), 16 * 24 * 60)->create(['doctor_id' => $doctor->id, 'status' => 'blocked']);
        $booking = Booking::factory()->create(['slot_id' => $booked->id]);

        $intervention = BookingIntervention::factory()->reschedule()->create(['booking_id' => $booking->id]);

        $newSlot = Slot::query()->findOrFail($intervention->new_slot_id);
        expect($newSlot->doctor_id)->toBe($doctor->id)
            ->and(CarbonImmutable::parse($newSlot->starts_at)->greaterThan(CarbonImmutable::parse($booked->refresh()->ends_at)))->toBeTrue();
    });

    it('needs the decision time once decided, and the link of each settlement', function (string $settlement, string $constraint): void {
        $intervention = portalIntervention('dearer');

        schemaRefuses(fn () => $intervention->fresh()?->update(['patient_decision' => 'accepted']), 'booking_interventions_decided_check');
        schemaRefuses(fn () => $intervention->fresh()?->update(portalAccept(['settlement' => $settlement])), $constraint);
    })->with([
        'due' => ['due', 'booking_interventions_settlement_due_check'],
        'wallet and due' => ['wallet_and_due', 'booking_interventions_settlement_due_check'],
        'paid now' => ['paid_now', 'booking_interventions_settlement_paid_check'],
        'wallet and paid' => ['wallet_and_paid', 'booking_interventions_settlement_paid_check'],
    ]);

    it('settles an accepted dearer pass as a due, from the wallet, or in its own checkout', function (): void {
        $due = portalIntervention('dearer');
        schemaAccepts(fn () => $due->fresh()?->update(portalAccept(['settlement' => 'due', 'patient_due_id' => portalMissingId()])));

        $wallet = portalIntervention('dearer');
        schemaAccepts(fn () => $wallet->fresh()?->update(portalAccept(['settlement' => 'wallet'])));

        $paid = portalIntervention('dearer');
        $checkout = portalFeeDifferenceCheckout($paid);
        schemaAccepts(fn () => $paid->fresh()?->update(portalAccept(['settlement' => 'paid_now', 'fee_difference_checkout_id' => $checkout->id])));
    });

    it('takes only a fee-difference checkout whose purpose is this intervention (composite FK, decision 5)', function (): void {
        $intervention = portalIntervention('dearer');
        $other = Checkout::factory()->create(['purpose_type' => 'fee_difference']);

        schemaRefuses(fn () => $intervention->fresh()?->update(portalAccept(['settlement' => 'paid_now', 'fee_difference_checkout_id' => $other->id])), 'booking_interventions_fee_difference_checkout_foreign');
    });

    it('credits a cheaper pass only through a refund that names this intervention (composite FK, decision 5)', function (): void {
        $intervention = portalIntervention('cheaper');
        $other = portalFeeDifferenceRefund(portalMissingId());

        schemaRefuses(fn () => $intervention->fresh()?->update(['settlement' => 'wallet_credit', 'refund_id' => $other->id]), 'booking_interventions_refund_foreign');
        $own = portalFeeDifferenceRefund($intervention->id);
        schemaAccepts(fn () => $intervention->fresh()?->update(['settlement' => 'wallet_credit', 'refund_id' => $own->id]));
    });

    it('refuses a wallet credit on a dearer pass', function (): void {
        $intervention = portalIntervention('dearer');
        $refund = portalFeeDifferenceRefund($intervention->id);

        schemaRefuses(fn () => $intervention->fresh()?->update(portalAccept(['settlement' => 'wallet_credit', 'refund_id' => $refund->id])), 'booking_interventions_settlement_wallet_credit_check');
    });

    it('keeps one open decision per booking', function (): void {
        $first = portalIntervention('dearer');
        $again = fn () => BookingIntervention::factory()->pass(500, 800)->create([
            'booking_id' => $first->booking_id, 'support_task_id' => $first->support_task_id]);

        schemaRefuses($again, 'booking_interventions_one_pending_unique');
        $first->update(['patient_decision' => 'declined', 'decided_at' => CarbonImmutable::now()]);
        schemaAccepts($again);
    });
});

describe('booking_interventions: guards (decision 11, R2)', function (): void {
    it('is born pending or not needed: a decision is always an update', function (string $decision): void {
        schemaRefuses(fn () => portalIntervention('dearer', ['patient_decision' => $decision, 'decided_at' => CarbonImmutable::now(), 'decision_due_at' => null]),
            "it is created pending or not_needed, not {$decision}");
    })->with(['accepted', 'declined', 'lapsed']);

    it("is written by the booking's own doctor", function (): void {
        $booking = Booking::factory()->create();

        schemaRefuses(fn () => portalIntervention('cancel', ['booking_id' => $booking->id, 'doctor_id' => Doctor::factory()->create()->id]), "is not the doctor of booking {$booking->id}");
    });

    it('refuses an intervention on a booking that has no doctor yet', function (): void {
        $booking = Booking::factory()->instant()->create();

        schemaRefuses(fn () => portalIntervention('cancel', ['booking_id' => $booking->id, 'doctor_id' => Doctor::factory()->create()->id]), "is not the doctor of booking {$booking->id}");
    });

    it('moves the decision forward only: pending to accepted, declined or lapsed, final after that', function (): void {
        $accepted = portalIntervention('dearer');
        schemaAccepts(fn () => $accepted->fresh()?->update(portalAccept(['settlement' => 'wallet'])));
        schemaRefuses(fn () => $accepted->fresh()?->update(['patient_decision' => 'declined']), 'patient decision may not move from accepted to declined');

        $lapsed = portalIntervention('dearer');
        $lapsed->update(['patient_decision' => 'lapsed', 'decided_at' => CarbonImmutable::now()]);
        schemaRefuses(fn () => $lapsed->fresh()?->update(['patient_decision' => 'pending', 'decided_at' => null]), 'patient decision may not move from lapsed to pending');

        $cancel = portalIntervention('cancel');
        schemaRefuses(fn () => $cancel->fresh()?->update(['patient_decision' => 'pending', 'decision_due_at' => CarbonImmutable::now()->addHour()]), 'patient decision may not move from not_needed to pending');
    });

    it('never changes what the doctor did, to whom, for how much, or its task', function (string $column): void {
        $intervention = portalIntervention('dearer');
        $value = match ($column) {
            'booking_id' => Booking::factory()->create()->id,
            'doctor_id', 'new_doctor_id' => Doctor::factory()->create()->id,
            'action' => 'cancel',
            'reason' => 'Another reason entirely',
            'new_slot_id' => Slot::factory()->create()->id,
            'old_fee_taka' => 400,
            'new_fee_taka' => 900,
            'fee_difference_taka' => 300,
            'support_task_id' => SupportTask::factory()->create()->id,
        };

        schemaRefuses(fn () => $intervention->fresh()?->update([$column => $value]), 'booking, doctor, action, reason, new doctor, new slot, fees and support task never change');
    })->with(['booking_id', 'doctor_id', 'action', 'reason', 'new_doctor_id', 'new_slot_id', 'old_fee_taka', 'new_fee_taka', 'fee_difference_taka', 'support_task_id']);

    it('sets each link and the settlement once', function (string $column): void {
        $intervention = portalIntervention('dearer');
        $checkout = portalFeeDifferenceCheckout($intervention);
        $intervention->update(portalAccept([
            'settlement' => 'paid_now',
            'fee_difference_checkout_id' => $checkout->id,
            'new_booking_id' => Booking::factory()->create()->id,
            'notification_id' => portalMissingId(),
            'patient_due_id' => portalMissingId(),
        ]));
        $value = match ($column) {
            'settlement' => 'wallet_and_paid',
            'fee_difference_checkout_id', 'decided_at' => null,
            'new_booking_id' => Booking::factory()->create()->id,
            'notification_id', 'patient_due_id' => portalMissingId(),
        };

        schemaRefuses(fn () => $intervention->fresh()?->update([$column => $value]), "{$column} is set once");
    })->with(['settlement', 'fee_difference_checkout_id', 'decided_at', 'new_booking_id', 'notification_id', 'patient_due_id']);

    it('sets the refund once', function (): void {
        $intervention = portalIntervention('cheaper');
        $intervention->update(['settlement' => 'wallet_credit', 'refund_id' => portalFeeDifferenceRefund($intervention->id)->id]);

        schemaRefuses(fn () => $intervention->fresh()?->update(['refund_id' => null]), 'refund_id is set once');
    });

    it('is never deleted, and TRUNCATE is refused', function (): void {
        $intervention = portalIntervention('cancel');

        schemaRefuses(fn () => DB::table('booking_interventions')->where('id', $intervention->id)->delete(), 'an intervention is never deleted');
        // TRUNCATE waits for no deferred event, and patient_dues points here since 2026_12_14_001900: fire the pending
        // checks first and CASCADE, so the table's own refusal is what answers.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        schemaRefuses(fn () => DB::statement('TRUNCATE booking_interventions CASCADE'), 'TRUNCATE refused');
    });

    it('keeps the targets later composite FKs need', function (): void {
        $names = DB::table('pg_constraint')->whereIn('conname', [
            'booking_interventions_id_booking_unique', 'refunds_id_cause_ref_unique', 'doctor_chats_id_ai_chat_session_unique',
        ])->pluck('conname')->all();

        expect($names)->toHaveCount(3);
    });
});

/**
 * A day of stats for a fresh doctor (no model: a job writes this keyed table with plain upserts, decision 1).
 *
 * @return array<string, mixed>
 */
function portalStatsRow(array $values = []): array
{
    return [
        'doctor_id' => Doctor::factory()->create()->id,
        'day' => '2026-12-14',
        'consults' => 12,
        'avg_wait_s' => 300,
        'avg_duration_s' => 600,
        'no_shows' => 1,
        'rating_count' => 10,
        'rating_sum' => 46,
        'earnings_taka' => 4800,
        ...$values,
    ];
}

describe('doctor_daily_stats (decision 16)', function (): void {
    it('refuses negative counts and money', function (string $column): void {
        schemaRefuses(fn () => DB::table('doctor_daily_stats')->insert(portalStatsRow([$column => -1])), "doctor_daily_stats_{$column}_check");
    })->with(['consults', 'avg_wait_s', 'avg_duration_s', 'no_shows', 'rating_count', 'rating_sum', 'earnings_taka']);

    it('keeps one row per doctor and day, and upserts', function (): void {
        $row = portalStatsRow();
        DB::table('doctor_daily_stats')->insert($row);

        schemaRefuses(fn () => DB::table('doctor_daily_stats')->insert($row), 'doctor_daily_stats_pkey');
        DB::table('doctor_daily_stats')->upsert([['consults' => 13] + $row], ['doctor_id', 'day'], ['consults']);
        expect(DB::table('doctor_daily_stats')->where('doctor_id', $row['doctor_id'])->value('consults'))->toBe(13);
        schemaAccepts(fn () => DB::table('doctor_daily_stats')->insert(['day' => '2026-12-15'] + $row));
    });

    it('accepts empty averages, refuses a missing doctor, and goes with its doctor (CASCADE, spec)', function (): void {
        schemaAccepts(fn () => DB::table('doctor_daily_stats')->insert(portalStatsRow(['avg_wait_s' => null, 'avg_duration_s' => null])));
        schemaRefuses(fn () => DB::table('doctor_daily_stats')->insert(portalStatsRow(['doctor_id' => portalMissingId()])), 'doctor_daily_stats_doctor_id_foreign');
        expect(portalDeleteRule('doctor_daily_stats_doctor_id_foreign'))->toBe('c');
    });
});

/*
 * The doctor rule of booking_interventions under real concurrency: a pass of the booking (bookings.doctor_id
 * changes) and an intervention by the old doctor. Two connections that really COMMIT; rows are removed at the end.
 */
function portalRaceConnection(string $name): PDO
{
    $default = config('database.default');
    config(["database.connections.{$name}" => config("database.connections.{$default}")]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function portalRaceExec(PDO $pdo, string $sql, array $params = []): void
{
    $pdo->prepare($sql)->execute($params);
}

/** Runs $sql on $pdo in its own transaction; returns the database error text, or null when it committed. */
function portalRaceTry(PDO $pdo, string $sql, array $params = []): ?string
{
    $pdo->beginTransaction();
    try {
        portalRaceExec($pdo, $sql, $params);
        $pdo->commit();

        return null;
    } catch (PDOException $e) {
        $pdo->rollBack();

        return $e->getMessage();
    }
}

/** Factories on the committing connection portal_race_a. */
function portalRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('portal_race_a');
    try {
        return DB::connection('portal_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

describe('booking_interventions: the doctor rule under real concurrency', function (): void {
    beforeEach(function (): void {
        $this->a = portalRaceConnection('portal_race_a');
        $this->b = portalRaceConnection('portal_race_b');
        $this->b->exec("SET lock_timeout = '300ms'");
        // Two milliseconds back: a PHP-made UUIDv7 of this same millisecond may sort below a database-made one.
        $this->marker = (string) $this->a->query("SELECT uuidv7(interval '-2 milliseconds')::text")->fetchColumn();
    });

    afterEach(function (): void {
        foreach (['a', 'b'] as $side) {
            if ($this->{$side}->inTransaction()) {
                $this->{$side}->rollBack();
            }
            $this->{$side}->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        // Every row committed since the marker, in every table keyed by a time-ordered uuid (triggers off for this
        // cleanup session only), plus the keyless doctor_specialities rows the doctor factory may add.
        $this->a->exec('SET session_replication_role = replica');
        $tables = $this->a->query("SELECT c.relname FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
            WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
        // A doctor has a random id, so the marker finds them by their login.
        portalRaceExec($this->a, 'DELETE FROM doctor_specialities WHERE doctor_id IN (SELECT id FROM doctors WHERE user_id >= ?::uuid)', [$this->marker]);
        portalRaceExec($this->a, 'DELETE FROM doctors WHERE user_id >= ?::uuid', [$this->marker]);
        foreach ($tables as $table) {
            portalRaceExec($this->a, "DELETE FROM \"{$table}\" WHERE id >= ?::uuid", [$this->marker]);
        }
        portalRaceExec($this->a, 'DELETE FROM ledger_balances WHERE account_id >= ?::uuid', [$this->marker]);
        $this->a->exec('SET session_replication_role = DEFAULT');
        DB::purge('portal_race_a');
        DB::purge('portal_race_b');
    });

    it('waits for a pass in flight, then refuses the old doctor (READ COMMITTED) or loses (REPEATABLE READ)', function (string $isolation): void {
        $ids = portalRaceCommitted(function (): array {
            $from = Doctor::factory()->create();
            $to = Doctor::factory()->create();
            $booking = Booking::factory()->instant()->create(['doctor_id' => $from->id, 'status' => 'assigned']);
            $task = SupportTask::factory()->create(['booking_id' => $booking->id, 'person_id' => $booking->person_id]);

            return ['from' => (string) $from->id, 'to' => (string) $to->id, 'booking' => (string) $booking->id, 'task' => (string) $task->id];
        });
        $insert = "INSERT INTO booking_interventions (booking_id, doctor_id, action, reason, patient_decision, support_task_id, acted_by_user_id, once_key, old_start)
            SELECT ?, d.id, 'cancel', 'Doctor is unwell today', 'not_needed', ?, d.user_id, uuidv7()::text, now() + interval '1 day' FROM doctors d WHERE d.id = ?";
        $by = fn (string $doctor): array => [$ids['booking'], $ids['task'], $doctor];

        // A passes the booking to another doctor and holds its transaction open.
        $this->a->beginTransaction();
        portalRaceExec($this->a, 'UPDATE bookings SET doctor_id = ? WHERE id = ?', [$ids['to'], $ids['booking']]);

        // B must wait for A (the guard's no-op UPDATE of the booking row): its short lock timeout shows it.
        expect(portalRaceTry($this->b, $insert, $by($ids['from'])))->toContain('lock timeout');

        // B takes its snapshot while A is still open, then A commits; B then writes as the old doctor.
        $this->b->exec("SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL {$isolation}");
        $this->b->beginTransaction();
        $this->b->query('SELECT doctor_id FROM bookings WHERE id = '.$this->b->quote($ids['booking']))->fetchColumn();
        $this->a->commit();

        $error = null;
        try {
            portalRaceExec($this->b, $insert, $by($ids['from']));
            $this->b->commit();
        } catch (PDOException $e) {
            $error = $e->getMessage();
            $this->b->rollBack();
        }

        expect($error)->toContain($isolation === 'READ COMMITTED' ? 'is not the doctor of booking' : 'could not serialize access');
        // The new doctor may write it.
        $this->b->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED');
        expect(portalRaceTry($this->b, $insert, $by($ids['to'])))->toBeNull()
            ->and((int) $this->a->query('SELECT count(*) FROM booking_interventions WHERE booking_id = '.$this->a->quote($ids['booking']))->fetchColumn())->toBe(1);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);
});
