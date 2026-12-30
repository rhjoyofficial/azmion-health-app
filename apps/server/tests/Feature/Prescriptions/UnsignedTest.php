<?php

declare(strict_types=1);

use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Prescriptions\Jobs\ChaseUnsignedJob;
use App\Modules\Prescriptions\Jobs\DropOldChangesJob;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Reads\UnsignedPrescriptions;
use Database\Factories\Prescriptions\IngredientFactory;
use Tests\Support\RxFixtures;

/*
 * What nobody signed (plan-WP-17 decisions 24 to 26): the doctor is reminded once, the office sees who waits too long, an old change goes
 * and the signed version stays, and the patient hears when our office closed the consult.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->told = fn (User $user, string $key) => Notification::query()->where('user_id', $user->id)->where('template_key', $key)->get();
});

it('reminds the doctor once, half an hour after the call, in the app alone', function (): void {
    $this->clock->advance('29 minutes');
    dispatch_sync(new ChaseUnsignedJob);
    expect(($this->told)($this->doctor, 'consult.not_signed'))->toHaveCount(0);

    $this->clock->advance('1 minute');
    dispatch_sync(new ChaseUnsignedJob);
    $this->clock->advance('5 minutes');
    dispatch_sync(new ChaseUnsignedJob);

    $notices = ($this->told)($this->doctor, 'consult.not_signed');
    expect($notices)->toHaveCount(1)
        ->and($notices->sole()->data)->toMatchArray(['type' => 'consult_prescription', 'id' => $this->consult->id])
        ->and(MessageLog::query()->where('template_key', 'consult.not_signed')->where('channel', 'sms')->count())->toBe(0);
});

it('does not remind who has signed or ended without a prescription', function (): void {
    [$other, $otherDoctor] = RxFixtures::writing();
    RxFixtures::post("/console/consults/{$other->id}/close", ['kind' => 'no_prescription', 'reason' => 'The talk was enough for her'])->assertOk();
    RxFixtures::freshLogin($this->doctor);
    RxFixtures::signed($this->consult);
    $this->clock->advance('2 hours');
    dispatch_sync(new ChaseUnsignedJob);

    expect(($this->told)($this->doctor, 'consult.not_signed'))->toHaveCount(0)
        ->and(($this->told)($otherDoctor, 'consult.not_signed'))->toHaveCount(0);
});

it('gives the office who waits two hours, and a doctor only the own ones', function (): void {
    $unsigned = app(UnsignedPrescriptions::class);
    [$later] = RxFixtures::writing();
    expect($unsigned->forOffice()->count())->toBe(0)
        ->and($unsigned->for($this->consult->doctor_id)->pluck('id')->all())->toBe([$this->consult->id]);

    $this->clock->advance('2 hours');
    expect($unsigned->forOffice()->pluck('id')->sort()->values()->all())->toBe(collect([$this->consult->id, $later->id])->sort()->values()->all());
});

it('deletes a change a day after its last word and leaves the signed version and a first draft alone', function (): void {
    $prescription = RxFixtures::signed($this->consult);
    RxFixtures::post("/console/prescriptions/{$prescription->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    [$other] = RxFixtures::writing();
    RxFixtures::save($other, [RxFixtures::lineInput()])->assertOk();

    $this->clock->advance('23 hours');
    dispatch_sync(new DropOldChangesJob);
    expect(PrescriptionVersion::query()->where('prescription_id', $prescription->id)->count())->toBe(2);

    $this->clock->advance('1 hour');
    dispatch_sync(new DropOldChangesJob);
    expect(PrescriptionVersion::query()->where('prescription_id', $prescription->id)->sole()->status)->toBe('signed')
        ->and($prescription->refresh()->status)->toBe('signed')
        ->and(Prescription::query()->where('consult_id', $other->id)->count())->toBe(1);
});

it('tells the patient by app and SMS that our office closed the consult, without a sum and without a reason', function (): void {
    RxFixtures::save($this->consult, [RxFixtures::lineInput()])->assertOk();
    RxFixtures::supervisor();
    RxFixtures::post("/console/office/consults/{$this->consult->id}/close-for-doctor", ['reason' => 'The doctor is in hospital'])->assertOk();

    $patient = User::query()->findOrFail(Person::query()->findOrFail($this->consult->person_id)->user_id);
    $notice = ($this->told)($patient, 'consult.closed_for_doctor')->sole();
    $sms = MessageLog::query()->where('template_key', 'consult.closed_for_doctor')->where('channel', 'sms')->sole();
    expect($notice->data)->toMatchArray(['type' => 'booking', 'id' => $this->consult->booking_id])
        ->and($notice->toJson().$sms->toJson())->not->toContain('hospital')->not->toContain('paracetamol');
});
