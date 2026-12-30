<?php

declare(strict_types=1);

use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Actions\DoctorOut\AgreeToNewTime;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Support\BookingMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\NoShowFixtures as N;
use Tests\Support\OfficeFixtures;
use Tests\Support\SignUpFixtures;

uses(RefreshDatabase::class);

/*
 * A patient who does not come to a time the DOCTOR chose (plan-WP-19 Default 2, setting noshow.free_after_doctor_move): perhaps they never
 * read the message, so everything goes back. From "this time fits me" on, and once they have chosen a time themselves, the rule of
 * plan-WP-12 decision 41 counts; it keeps the whole price here.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    DoctorOutFixtures::works($this->doctor);
    $this->booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, DoctorOutFixtures::AT);
    DoctorOutFixtures::reschedule(DoctorOutFixtures::login($this->doctor), $this->booking, DoctorOutFixtures::time($this->doctor, '2027-01-19 10:00'));
    $this->agree = fn () => app(AgreeToNewTime::class)->handle($this->user, $this->person->id, $this->booking->id);
    $this->missed = function (Presence $presence = Presence::PatientMissing): void {
        N::presence($presence);
        $this->clock->set($this->booking->refresh()->scheduled_start->addMinutes(10));
        N::check();
    };
});

it('gives everything back when nobody said that the time fits, and the record says why', function (): void {
    ($this->missed)();

    expect(N::state($this->booking))->toBe(['no_show_patient', 'patient_no_show 10000'])
        ->and(NoShowRecord::query()->sole()->rule_snapshot)
        ->toBe(['noshow.patient_fee_kept_bp' => 10000, 'noshow.patient_grace_minutes' => 10, 'noshow.free_after_doctor_move' => 1]);
});

it('keeps to the usual rule after "this time fits me"', function (): void {
    ($this->agree)();
    ($this->missed)();

    expect(N::state($this->booking))->toBe(['no_show_patient', 'patient_no_show 0'])
        ->and(NoShowRecord::query()->sole()->rule_snapshot)->toBe(['noshow.patient_fee_kept_bp' => 10000, 'noshow.patient_grace_minutes' => 10]);
});

it('keeps to the usual rule for a time the patient chose after that', function (): void {
    app()->forgetScopedInstances();
    app(MoveBooking::class)->handle($this->user, $this->person->id, $this->booking->id, DoctorOutFixtures::time($this->doctor, '2027-01-20 09:00'), MyBookingFixtures::version($this->booking->id));
    ($this->missed)();

    expect(N::state($this->booking))->toBe(['no_show_patient', 'patient_no_show 0']);
});

it('keeps to the usual rule when the setting is off', function (): void {
    SignUpFixtures::setting('noshow.free_after_doctor_move', false);
    ($this->missed)();

    expect(N::state($this->booking))->toBe(['no_show_patient', 'patient_no_show 0']);
});

it('changes nothing for a doctor who does not come to the time they chose', function (): void {
    ($this->missed)(Presence::DoctorMissing);

    expect(N::state($this->booking))->toBe(['no_show_doctor', 'doctor_no_show 10000'])
        ->and(NoShowRecord::query()->sole()->rule_snapshot)->not->toHaveKey('noshow.free_after_doctor_move');
});

it('is the share of the rule and no gift of the office, whatever the setting says later', function (): void {
    ($this->missed)();
    N::overrule(OfficeFixtures::office(['FIN']), $this->booking, 'patient', 10000);
    SignUpFixtures::setting('noshow.free_after_doctor_move', false);
    app()->forgetScopedInstances();

    expect(DB::transaction(fn () => app(BookingMoney::class)->lock($this->booking->id)))->refundBp->toBe(10000)->ruleBp->toBe(10000);
});
