<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Models\NoShowRecord;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\NoShowFixtures as N;
use Tests\Support\OfficeFixtures;

uses(RefreshDatabase::class);

/* Who did not come to a booked time (plan-WP-12 decision 41). The start is 09:00 of 17 January in Dhaka. */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    (new NotificationTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-17 09:00');
    $this->after = fn (int $minutes) => $this->clock->set($this->booking->scheduled_start->addMinutes($minutes));
});

it('judges by who was there and by the minutes, the doctor first', function (Presence $presence, int $minutes, array $rules, string $status, ?string $owed): void {
    N::rules($this->booking, $rules);
    N::presence($presence);
    ($this->after)($minutes);
    N::check();
    expect(N::state($this->booking))->toBe([$status, $owed]);
})->with([
    'nobody knows, an hour later' => [Presence::Unknown, 60, [], 'confirmed', null],
    'both were there' => [Presence::Both, 60, [], 'confirmed', null],
    'the doctor, a minute too early' => [Presence::DoctorMissing, 4, [], 'confirmed', null],
    'the doctor, or nobody at all' => [Presence::DoctorMissing, 5, [], 'no_show_doctor', 'doctor_no_show 10000'],
    'the patient, a minute too early' => [Presence::PatientMissing, 9, [], 'confirmed', null],
    'the patient, while the doctor waited' => [Presence::PatientMissing, 10, [], 'no_show_patient', 'patient_no_show 0'],
    'the numbers swapped: the doctor, too early' => [Presence::DoctorMissing, 9, ['doctorGraceMinutes' => 10, 'patientGraceMinutes' => 5], 'confirmed', null],
    'the numbers swapped: the doctor' => [Presence::DoctorMissing, 10, ['doctorGraceMinutes' => 10, 'patientGraceMinutes' => 5], 'no_show_doctor', 'doctor_no_show 10000'],
    'the numbers swapped: the patient' => [Presence::PatientMissing, 5, ['doctorGraceMinutes' => 10, 'patientGraceMinutes' => 5], 'no_show_patient', 'patient_no_show 0'],
    'the doctor by the share of that booking' => [Presence::DoctorMissing, 5, ['doctorNoShowBp' => 9000], 'no_show_doctor', 'doctor_no_show 9000'],
    'the patient by the share of that booking' => [Presence::PatientMissing, 10, ['patientFeeKeptBp' => 3000], 'no_show_patient', 'patient_no_show 7000'],
]);

it('judges nobody while nobody can say who was there: the answer of today, before the calls are built', function (): void {
    ($this->after)(600);
    N::check();
    expect(N::state($this->booking))->toBe(['confirmed', null])->and(NoShowRecord::query()->count())->toBe(0);
});

it('writes the whole end once: record, time, consult, history, log, notice and the event for the money', function (Presence $presence, string $party, array $values, string $notice): void {
    Event::fake([BookingCancelled::class]);
    N::presence($presence);
    ($this->after)(12);
    N::check();
    N::check();

    $record = NoShowRecord::query()->sole();
    expect($record->only(['booking_id', 'party', 'rule_snapshot', 'fee_taka', 'overridden_at']))
        ->toBe(['booking_id' => $this->booking->id, 'party' => $party, 'rule_snapshot' => $values, 'fee_taka' => 500, 'overridden_at' => null])
        ->and($record->detected_at->equalTo(now()))->toBeTrue()
        ->and(CalendarFixtures::state((string) $this->booking->slot_id)[0])->toBe('open')
        ->and(DB::table('consults')->where('booking_id', $this->booking->id)->value('status'))->toBe('cancelled')
        ->and(DB::table('booking_status_history')->where('to_status', "no_show_{$party}")->get(['reason', 'changed_by'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['reason' => "{$party}_no_show", 'changed_by' => null]])
        ->and(AccessFixtures::audits('booking.ended'))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->user, $notice))->toBe(1);
    Event::assertDispatchedTimes(BookingCancelled::class, 1);
})->with([
    'the doctor' => [Presence::DoctorMissing, 'doctor', ['refunds.doctor_no_show_bp' => 10000, 'noshow.doctor_grace_minutes' => 5], 'booking.no_show_doctor'],
    'the patient' => [Presence::PatientMissing, 'patient', ['noshow.patient_fee_kept_bp' => 10000, 'noshow.patient_grace_minutes' => 10], 'booking.no_show_patient'],
]);

it('writes no debt for a consult that cost nothing', function (): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['fee_taka' => 0]);
    N::presence(Presence::DoctorMissing);
    ($this->after)(5);
    N::check();
    expect(N::state($this->booking))->toBe(['no_show_doctor', null])->and(NoShowRecord::query()->sole()->fee_taka)->toBe(0);
});

it('leaves alone a booking whose doctor cannot come, one that runs, and one of last week', function (Closure $given, int $minutes, string $status): void {
    $given->call($this);
    N::presence(Presence::DoctorMissing);
    ($this->after)($minutes);
    N::check();
    expect(N::state($this->booking))->toBe([$status, null]);
})->with([
    'the doctor is out: decision 31 ends it' => [function (): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['doctor_out_since' => now()]);
    }, 30, 'confirmed'],
    'the call runs' => [function (): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'in_call']);
    }, 30, 'in_call'],
    'a week ago: people have looked at it' => [fn () => null, 7 * 24 * 60 + 1, 'confirmed'],
]);

it('goes on when one of them fails, and says so', function (): void {
    $next = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-17 09:30');
    Exceptions::fake();
    // The newest is looked at first.
    N::presence(fn (string $id): Presence => $id === $next->id ? throw new RuntimeException('the server of the calls is down') : Presence::DoctorMissing);
    ($this->after)(60);
    N::check();
    expect(N::state($this->booking)[0])->toBe('no_show_doctor')->and(N::state($next)[0])->toBe('confirmed');
    Exceptions::assertReported(fn (RuntimeException $fault): bool => $fault->getMessage() === 'the server of the calls is down');
});

describe('a doctor who often does not come', function (): void {
    beforeEach(function (): void {
        $this->office = OfficeFixtures::office();
        N::presence(Presence::DoctorMissing);
        ($this->after)(5);
        $this->told = fn (): int => AccessFixtures::notices($this->office, 'staff.doctor_no_shows');
        $this->again = function (string $at): void {
            $booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, $at);
            $this->clock->set($booking->scheduled_start->addMinutes(5));
            N::check();
        };
    });

    it('is shown to the office once in thirty days, at the third time', function (): void {
        N::missed($this->doctor, $this->user, $this->person->id, '2027-01-10 09:00');
        N::check();
        expect(($this->told)())->toBe(0);
        ($this->again)('2027-01-18 09:00');
        expect(($this->told)())->toBe(1);
        ($this->again)('2027-01-19 09:00');
        expect(($this->told)())->toBe(1);
        // A month on it is news again, when it still happens.
        ($this->again)('2027-02-15 09:00');
        expect(($this->told)())->toBe(2);
        $notice = DB::table('notifications')->where('template_key', 'staff.doctor_no_shows')->orderBy('created_at')->first();
        expect(json_decode((string) $notice->data, true))->toBe(['id' => $this->doctor, 'type' => 'doctor'])
            ->and(DB::table('notifications')->where('template_key', 'staff.doctor_no_shows')->where('user_id', '<>', $this->office->id)->count())->toBe(0);
    });

    it('is neither judged nor counted while nobody knows, and is judged at the next look after the answer changes', function (Presence $then, string $status, int $told): void {
        // Decision 41: a doctor who is still in the call before this one. Here one single no-show is shown to the office.
        DB::table('setting_definitions')->where('key', 'noshow.doctor_flag_after_count')->update(['default_value' => '1']);
        app(SettingsService::class)->forget(['noshow.doctor_flag_after_count']);
        N::presence(Presence::Unknown);
        foreach ([5, 19] as $minutes) {
            ($this->after)($minutes);
            N::check();
            expect(N::state($this->booking))->toBe(['confirmed', null])->and(NoShowRecord::query()->count())->toBe(0)->and(($this->told)())->toBe(0);
        }

        N::presence($then);
        ($this->after)(20);
        N::check();
        expect(N::state($this->booking)[0])->toBe($status)->and(NoShowRecord::query()->count())->toBe($told)->and(($this->told)())->toBe($told);
    })->with([
        'the doctor never came' => [Presence::DoctorMissing, 'no_show_doctor', 1],
        'the doctor came late' => [Presence::Both, 'confirmed', 0],
    ]);

    it('is not shown for what a person overruled, for what is older, or for another doctor', function (Closure $given): void {
        N::missed($this->doctor, $this->user, $this->person->id, '2027-01-11 09:00');
        $given->call($this, fn (string $at, ?string $doctor = null): NoShowRecord => N::missed($doctor ?? $this->doctor, $this->user, $this->person->id, $at));
        N::check();
        expect(N::state($this->booking)[0])->toBe('no_show_doctor')->and(($this->told)())->toBe(0);
    })->with([
        'overruled' => [function (Closure $missed): void {
            $missed('2027-01-10 09:00')->forceFill(['overridden_at' => now(), 'overridden_by' => $this->office->id, 'override_reason' => N::REASON])->save();
        }],
        'older' => [fn (Closure $missed) => $missed('2026-12-18 08:59')],
        'another doctor' => [fn (Closure $missed) => $missed('2027-01-10 09:00', CalendarFixtures::doctor())],
    ]);

    it('asks the setting how often', function (): void {
        DB::table('setting_definitions')->where('key', 'noshow.doctor_flag_after_count')->update(['default_value' => '1']);
        app(SettingsService::class)->forget(['noshow.doctor_flag_after_count']);
        N::check();
        expect(($this->told)())->toBe(1);
    });
});
