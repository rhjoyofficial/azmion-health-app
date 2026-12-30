<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Models\NoShowRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\NoShowFixtures as N;
use Tests\Support\OfficeFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/* A doctor of "a doctor now" said yes, and then (plan-WP-12 decision 41): the same minutes, counted from the yes. */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Q::boot();
    $this->doctor = RosterFixtures::doctor();
    $this->shift = Q::shift($this->doctor);
    $this->booking = Q::inLine();
    Q::tick();
    Q::taken($this->booking, $this->doctor);
});

it('calls people when nobody knows who was there, once, and judges nobody', function (): void {
    $office = OfficeFixtures::office();
    $supervisor = User::query()->findOrFail(DB::table('doctors as d')->join('duty_shift_members as m', 'm.doctor_id', '=', 'd.id')->where('m.role', 'supervisor')->value('d.user_id'));
    $told = fn (): array => [Q::told('staff.queue_silent_doctor'), AccessFixtures::notices($office, 'staff.queue_silent_doctor'), AccessFixtures::notices($supervisor, 'staff.queue_silent_doctor')];

    $this->clock->advance('4 minutes');
    N::check();
    expect($told())->toBe([0, 0, 0])->and(Q::entry($this->booking)->attention_at)->toBeNull();

    $this->clock->advance('1 minute');
    N::check();
    $this->clock->advance('1 minute');
    N::check();
    expect($told())->toBe([2, 1, 1])
        ->and(Q::entry($this->booking)->attention_at?->equalTo(now()->subMinute()))->toBeTrue()
        ->and(Q::state($this->booking))->toBe(['assigned', 'assigned', null, 'waiting'])
        ->and(Q::seat($this->shift, $this->doctor))->toBe('busy')
        ->and(json_decode((string) DB::table('notifications')->where('user_id', $office->id)->where('template_key', 'staff.queue_silent_doctor')->value('data'), true))
        ->toBe(['id' => $this->booking->id, 'type' => 'duty_patient']);
});

it('puts the patient back into the line when the doctor does not come: that is no no-show', function (): void {
    N::presence(Presence::DoctorMissing);
    $this->clock->advance('4 minutes');
    N::check();
    expect(Q::state($this->booking)[1])->toBe('assigned');

    $this->clock->advance('1 minute');
    N::check();
    expect(Q::state($this->booking))->toBe(['in_queue', 'waiting', null, 'waiting'])
        ->and(Q::seat($this->shift, $this->doctor))->toBe('away')
        ->and(NoShowRecord::query()->count())->toBe(0)
        ->and(DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('from_status', 'assigned')->pluck('reason')->all())->toBe(['doctor_no_show'])
        ->and(Q::told('booking.queue_back_in_line'))->toBe(1);
});

it('ends it when the patient does not come: the doctor is free, and the share is the one of the rule', function (): void {
    N::rules($this->booking, ['patientFeeKeptBp' => 6000]);
    N::presence(Presence::PatientMissing);
    $this->clock->advance('9 minutes');
    N::check();
    expect(Q::state($this->booking)[1])->toBe('assigned');

    $this->clock->advance('1 minute');
    N::check();
    N::check();
    expect(Q::state($this->booking))->toBe(['no_show_patient', 'left', 'patient_no_show 4000', 'cancelled'])
        ->and(Q::seat($this->shift, $this->doctor))->toBe('available')
        ->and(NoShowRecord::query()->sole()->only(['party', 'rule_snapshot', 'fee_taka']))
        ->toBe(['party' => 'patient', 'rule_snapshot' => ['noshow.patient_fee_kept_bp' => 6000, 'noshow.patient_grace_minutes' => 10], 'fee_taka' => Q::FEE])
        ->and(Q::told('booking.no_show_patient'))->toBe(1);
});

it('leaves a call that runs alone, and one where both are there', function (string $status, Presence $presence): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => $status]);
    N::presence($presence);
    $this->clock->advance('30 minutes');
    N::check();
    expect(Q::state($this->booking))->toBe([$status, 'assigned', null, 'waiting'])->and(Q::entry($this->booking)->attention_at)->toBeNull();
})->with(['it runs' => ['in_call', Presence::Unknown], 'both are there' => ['assigned', Presence::Both]]);
