<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Payments\Contracts\RefundDoor;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Prescriptions\Events\ConsultClosed;
use App\Modules\Prescriptions\Events\PrescriptionCancelled;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\RxFixtures;

/*
 * Cancelling and closing (plan-WP-17 decisions 24 and 26): what is dangerous can always be stopped by the one who signed it, a consult ends
 * once and with a reason, and only the office gives money back.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->close = fn (string $kind, string $reason = 'The talk was enough for her') => RxFixtures::post("/console/consults/{$this->consult->id}/close", ['kind' => $kind, 'reason' => $reason]);
    // A supervisor is a doctor and works on the console, the medical lead is staff and works in the admin area.
    $this->office = fn (string $area): string => "/{$area}/consults/{$this->consult->id}/close-for-doctor";
    $this->why = ['reason' => 'The doctor is in hospital'];
});

it('cancels at once, also after the days of reading and with papers that ran out, and takes the open change along', function (): void {
    $prescription = RxFixtures::signed($this->consult);
    RxFixtures::post("/console/prescriptions/{$prescription->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    Event::fake([PrescriptionCancelled::class]);
    $this->clock->advance('20 days');
    Doctor::query()->whereKey($this->consult->doctor_id)->update(['credentials_valid_until' => $this->clock->now()->subDay()->toDateString()]);
    RxFixtures::freshLogin($this->doctor);

    RxFixtures::post("/console/prescriptions/{$prescription->id}/cancel", ['reason' => 'She must not take it any more'])->assertOk()->assertJsonPath('status', 'cancelled');
    expect(PrescriptionVersion::query()->sole()->only(['status', 'cancel_reason', 'cancelled_by']))
        ->toBe(['status' => 'cancelled', 'cancel_reason' => 'She must not take it any more', 'cancelled_by' => $this->doctor->id]);
    RxFixtures::post("/console/prescriptions/{$prescription->id}/cancel", ['reason' => 'She must not take it any more'])->assertOk();
    Event::assertDispatchedTimes(PrescriptionCancelled::class, 1);
});

it('lets a new one be written after a cancel, with a new number, and leaves the end of the consult as it was', function (): void {
    $first = RxFixtures::signed($this->consult);
    $closedAt = $this->consult->refresh()->closed_at;
    RxFixtures::post("/console/prescriptions/{$first->id}/cancel", ['reason' => 'It was for somebody else'])->assertOk();
    $this->clock->advance('1 minute');
    $second = RxFixtures::signed($this->consult);

    expect($second->number)->not->toBe($first->number)
        ->and($second->status)->toBe('signed')
        ->and($this->consult->refresh()->closed_at)->toEqual($closedAt);
});

it('neither changes nor cancels a draft, and changes nothing after the days of reading', function (): void {
    $saved = RxFixtures::save($this->consult, [RxFixtures::lineInput()])->assertOk();
    foreach (['change', 'cancel'] as $what) {
        RxFixtures::post("/console/prescriptions/{$saved->json('prescriptionId')}/{$what}", ['reason' => 'A reason long enough'])->assertStatus(409)->assertJsonPath('code', 'not_signed');
    }
    RxFixtures::post("/console/prescriptions/{$saved->json('prescriptionId')}/sign", ['wordsHash' => RxFixtures::hash($this->consult, $saved->json('version'))])->assertOk();
    $this->clock->advance('15 days');
    RxFixtures::freshLogin($this->doctor);

    RxFixtures::post("/console/prescriptions/{$saved->json('prescriptionId')}/change", ['reason' => 'A reason long enough'])->assertStatus(409)->assertJsonPath('code', 'too_late');
});

it('closes without a prescription, with a reason, and throws the draft away', function (): void {
    Event::fake([ConsultClosed::class]);
    RxFixtures::save($this->consult, [RxFixtures::lineInput()])->assertOk();
    ($this->close)('no_prescription', 'short')->assertStatus(422);
    ($this->close)('no_prescription')->assertOk()->assertJsonPath('closeKind', 'no_prescription');
    ($this->close)('no_prescription')->assertOk();

    expect(Prescription::query()->count())->toBe(0)
        ->and($this->consult->refresh()->only(['status', 'close_reason_enc', 'closed_by']))
        ->toBe(['status' => 'closed', 'close_reason_enc' => 'The talk was enough for her', 'closed_by' => $this->doctor->id])
        ->and(Booking::query()->findOrFail($this->consult->booking_id)->refund_bp)->toBeNull();
    Event::assertDispatchedTimes(ConsultClosed::class, 1);
});

it('leaves "the call could not give care" to the office, unless that is settled already', function (): void {
    ($this->close)('unable_to_complete')->assertStatus(409)->assertJsonPath('code', 'office_decides');

    $this->consult->update(['service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound']);
    ($this->close)('unable_to_complete')->assertOk();
    expect($this->consult->refresh()->checklist_done_at)->toBeNull();
});

it('is closed by the office for a doctor who does not sign, and the patient gets the part of the setting back, once', function (string $role): void {
    RxFixtures::save($this->consult, [RxFixtures::lineInput()])->assertOk();
    Booking::query()->whereKey($this->consult->booking_id)->update(['status' => 'completed', 'pay_by' => null]);
    [$url, $other] = $role === 'SUP' ? [($this->office)('console/office'), ($this->office)('admin')] : [($this->office)('admin'), ($this->office)('console/office')];
    $actor = fn (bool $stepUp): User => $role === 'SUP' ? RxFixtures::supervisor($stepUp) : AccessFixtures::actor(['ML'], $stepUp);
    // The doctor of the consult: no door for them, on neither side.
    RxFixtures::post(($this->office)('admin'), $this->why)->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    RxFixtures::onConsole($this->doctor);
    RxFixtures::post(($this->office)('console/office'), $this->why)->assertForbidden();

    $actor(false);
    RxFixtures::post($url, $this->why)->assertForbidden()->assertJsonPath('code', 'step_up_required');
    $closer = $actor(true);
    RxFixtures::post($other, $this->why)->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    expect($this->consult->refresh()->status)->toBe('ended');

    RxFixtures::post($url, $this->why)->assertOk();
    RxFixtures::post($url, $this->why)->assertOk();
    expect($this->consult->refresh()->only(['close_kind', 'closed_for_doctor', 'closed_by']))
        ->toBe(['close_kind' => 'unable_to_complete', 'closed_for_doctor' => true, 'closed_by' => $closer->id])
        ->and(Prescription::query()->count())->toBe(0)
        ->and(Booking::query()->findOrFail($this->consult->booking_id)->only(['refund_bp', 'refund_reason']))->toBe(['refund_bp' => 10000, 'refund_reason' => 'call_not_enough']);
})->with(['SUP', 'ML']);

it('gives the part back whatever the office said about the call: the talk may have been enough, and there is still no paper (plan-WP-13 Interfaces, plan-WP-17 24)', function (?string $outcome): void {
    $this->consult->update(['service_outcome' => $outcome, 'service_outcome_note' => $outcome === 'not_enough' ? 'No sound' : null]);
    Booking::query()->whereKey($this->consult->booking_id)->update(['status' => 'completed', 'pay_by' => null]);
    RxFixtures::supervisor();
    RxFixtures::post(($this->office)('console/office'), $this->why)->assertOk();

    expect(Booking::query()->findOrFail($this->consult->booking_id)->only(['refund_bp', 'refund_reason']))->toBe(['refund_bp' => 10000, 'refund_reason' => 'call_not_enough'])
        ->and($this->consult->refresh()->service_outcome)->toBe($outcome);
})->with(['the call was enough' => ['enough'], 'the call was not enough' => ['not_enough'], 'nobody has said it yet' => [null]]);

it('leaves a part that is owed already as it is, and is itself the only one when it came first', function (bool $callFirst): void {
    $this->consult->update(['service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound']);
    Booking::query()->whereKey($this->consult->booking_id)->update(['status' => 'completed', 'pay_by' => null]);
    // What the end of the call does with "not enough", with another part so that the two can be told apart.
    $call = fn (): bool => app(RefundDoor::class)->owe($this->consult->booking_id, 5000, 'call_not_enough');
    if ($callFirst) {
        expect($call())->toBeTrue();
    }
    RxFixtures::supervisor();
    RxFixtures::post(($this->office)('console/office'), $this->why)->assertOk();

    expect($call())->toBeFalse()
        ->and(Booking::query()->findOrFail($this->consult->booking_id)->refund_bp)->toBe($callFirst ? 5000 : 10000)
        ->and(DB::table('audit_logs')->where('action', 'booking.refund_owed')->where('subject_id', $this->consult->booking_id)->count())->toBe(1);
})->with(['the call first' => true, 'the closing first' => false]);

it('is never closed by a supervisor for their own side: that would be their own word about the money', function (Closure $tie): void {
    Booking::query()->whereKey($this->consult->booking_id)->update(['status' => 'completed', 'pay_by' => null]);
    RxFixtures::onConsole($tie->call($this));
    $answer = RxFixtures::post(($this->office)('console/office'), $this->why)->assertStatus(409)->assertJsonPath('code', 'office_decides');
    expect($this->consult->refresh()->status)->toBe('ended')
        ->and(Booking::query()->findOrFail($this->consult->booking_id)->refund_bp)->toBeNull()
        ->and($answer->getContent())->not->toContain('rx_errors.');

    AccessFixtures::actor(['ML']);
    RxFixtures::post(($this->office)('admin'), $this->why)->assertOk();
    expect($this->consult->refresh()->closed_for_doctor)->toBeTrue();
})->with([
    'they are the doctor' => [function (): User {
        UserRole::factory()->code('SUP')->create(['user_id' => $this->doctor->id]);

        return $this->doctor;
    }],
    'they are the patient, with another login' => [function (): User {
        $boss = RxFixtures::supervisor();
        // The patient of the factory has no phone number yet: they get the one of the supervisor.
        DB::update('UPDATE users SET (phone_enc, phone_hash) = (SELECT boss.phone_enc, boss.phone_hash FROM users boss WHERE boss.id = ?) WHERE id = ?',
            [$boss->id, Person::query()->findOrFail($this->consult->person_id)->user_id]);

        return $boss;
    }],
    'they care for the patient' => [function (): User {
        $boss = RxFixtures::supervisor();
        PayFixtures::samePhone($boss, BookingFixtures::caregiver(Person::query()->findOrFail($this->consult->person_id), ['bookings']));

        return $boss;
    }],
    'they paid, and the patient is a stranger' => [function (): User {
        $payer = User::factory()->withPhone()->create();
        Checkout::factory()->paid()->create(['person_id' => $this->consult->person_id, 'payer_user_id' => $payer->id, 'purpose_type' => 'booking', 'purpose_id' => $this->consult->booking_id]);
        $boss = RxFixtures::supervisor();
        PayFixtures::samePhone($boss, $payer);

        return $boss;
    }],
    'the doctor of the consult is their mother' => [function (): User {
        $boss = RxFixtures::supervisor();
        $mother = User::factory()->withPhone()->create();
        $record = Person::factory()->create(['user_id' => $mother->id]);
        PayFixtures::samePhone($this->doctor, $mother);
        PayFixtures::samePhone($boss, BookingFixtures::caregiver($record, ['bookings']));

        return $boss;
    }],
    'they are married to the patient' => [function (): User {
        $boss = RxFixtures::supervisor();
        RxFixtures::marry($boss, Person::query()->findOrFail($this->consult->person_id));

        return $boss;
    }],
    'they are married to whoever paid' => [function (): User {
        [$payer, $record] = BookingFixtures::signedUp();
        Checkout::factory()->paid()->create(['person_id' => $this->consult->person_id, 'payer_user_id' => $payer->id, 'purpose_type' => 'booking', 'purpose_id' => $this->consult->booking_id]);
        $boss = RxFixtures::supervisor();
        RxFixtures::marry($boss, $record);

        return $boss;
    }],
    'they are married to the doctor' => [function (): User {
        $boss = RxFixtures::supervisor();
        [$atHome, $record] = BookingFixtures::signedUp();
        PayFixtures::samePhone($this->doctor, $atHome);
        RxFixtures::marry($boss, $record);

        return $boss;
    }],
]);

it('keeps the question open whether the call gave care, when nobody has answered it before the end', function (string $how): void {
    $this->consult->update(['service_outcome' => null]);
    Booking::query()->whereKey($this->consult->booking_id)->update(['status' => 'completed', 'pay_by' => null]);
    expect(Consult::query()->waitsForAnswer()->pluck('id')->all())->toBe([$this->consult->id]);
    match ($how) {
        'signed' => RxFixtures::signed($this->consult),
        'without a prescription' => ($this->close)('no_prescription')->assertOk(),
        'for the doctor' => [RxFixtures::supervisor(), RxFixtures::post(($this->office)('console/office'), $this->why)->assertOk()],
    };

    // The list of the office, its count and its alarm ask with this one question (Calls), so closing takes nothing away from them.
    expect($this->consult->refresh()->only(['status', 'service_outcome']))->toBe(['status' => 'closed', 'service_outcome' => null])
        ->and(Consult::query()->waitsForAnswer()->pluck('id')->all())->toBe([$this->consult->id]);
    // And the office can still answer it.
    $this->consult->update(['service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound']);
    expect(Consult::query()->waitsForAnswer()->count())->toBe(0);
})->with(['signed', 'without a prescription', 'for the doctor']);
