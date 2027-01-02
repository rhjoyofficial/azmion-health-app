<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Doctors\Actions\Review\ExpireCredentials;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Events\DoctorStatusChanged;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\LeftDoctorData;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\CalendarFixtures;
use Tests\Support\ReviewFixtures;

/*
 * Suspend, bring back, hide, show again, mark as left (plan-WP-11 decision 23; group B). Suspension stops all work, hiding
 * only the sale, leaving is final and never leaves a shift without a supervisor.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    ReviewFixtures::templates('doctor.status_suspended', 'doctor.status_reinstated', 'doctor.shift_swap_closed');
    $this->manager = AccessFixtures::actor(['ML']);
});

function wp11b_status(Doctor $doctor, string $action, string $reason = 'complaint in review', ?User $by = null, ?string $version = null): void
{
    app(SetDoctorStatus::class)->handle($by ?? test()->manager, $doctor->id, $action, $reason, $version ?? ReviewFixtures::version('doctors', $doctor->id));
}

/** A doctor with free times from 20:00 to 21:00 on every day; the first of the 18th is held by a patient. */
function wp11b_atWork(): array
{
    $doctor = ReviewFixtures::doctor();
    CalendarFixtures::fee(CalendarFixtures::primary($doctor->id), 'video');
    CalendarFixtures::everyDay($doctor->id, '20:00', '21:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor->id));
    CalendarFixtures::hold($held = CalendarFixtures::slotAt($doctor->id, '2027-01-18 20:00'));

    return [$doctor->refresh(), $held];
}

function wp11b_seatOf(string $shiftId, Doctor $doctor): ?DutyShiftMember
{
    return DutyShiftMember::query()->where('duty_shift_id', $shiftId)->where('doctor_id', $doctor->id)->first();
}

describe('suspend', function (): void {
    it('stops all work at once: no free time, off duty, and the held times are told', function (): void {
        Event::fake([DoctorScheduleClashFound::class, DoctorStatusChanged::class]);
        [$doctor, $held] = wp11b_atWork();
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-15 11:00', '2027-01-15 17:00');
        wp11b_seatOf($shift, $doctor)->transitionTo(DutyAvailability::Available, 'on duty', $doctor->user);

        wp11b_status($doctor, 'suspend');

        expect($doctor->refresh()->only(['status', 'is_bookable', 'is_hidden']))->toBe(['status' => 'suspended', 'is_bookable' => false, 'is_hidden' => false])
            ->and(CalendarFixtures::starts($doctor->id))->toBe([])
            ->and(CalendarFixtures::state($held))->toBe(['held', 'blocked'])
            ->and(wp11b_seatOf($shift, $doctor)->availability)->toBe('off')
            ->and(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.status_suspended']);
        $history = DB::table('doctor_status_history')->where('doctor_id', $doctor->id)->sole();
        expect([$history->from_status, $history->to_status, $history->reason, $history->changed_by])->toBe(['approved', 'suspended', 'complaint in review', $this->manager->id]);
        $audit = AccessFixtures::audits('doctor.status_changed');
        expect($audit)->toHaveCount(1)->and($audit[0]->reason)->toBe('complaint in review');
        Event::assertDispatched(DoctorScheduleClashFound::class, fn (DoctorScheduleClashFound $e): bool => [$e->cause, $e->slotIds] === ['suspended', [$held]]);
        Event::assertDispatched(DoctorStatusChanged::class, fn (DoctorStatusChanged $e): bool => [$e->from, $e->to] === ['approved', 'suspended']);
    });

    it('is undone by "bring back": the same free times, but duty is not switched on again', function (): void {
        [$doctor, $held] = wp11b_atWork();
        $open = CalendarFixtures::starts($doctor->id);
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-15 11:00', '2027-01-15 17:00');
        wp11b_seatOf($shift, $doctor)->transitionTo(DutyAvailability::Available, 'on duty', $doctor->user);
        DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor->id));
        wp11b_status($doctor, 'suspend');
        wp11b_status($doctor, 'reinstate', 'complaint closed');

        expect($doctor->refresh()->only(['status', 'is_bookable']))->toBe(['status' => 'approved', 'is_bookable' => true])
            ->and(CalendarFixtures::starts($doctor->id))->toBe($open)
            ->and(CalendarFixtures::state($held))->toBe(['held', 'open'])
            ->and(wp11b_seatOf($shift, $doctor)->availability)->toBe('off')
            ->and(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.status_suspended', 'doctor.status_reinstated']);
    });

    it('does not make a doctor bookable whose registration ended meanwhile', function (): void {
        $doctor = ReviewFixtures::doctor('2027-01-20');
        wp11b_status($doctor, 'suspend');
        $this->clock->set('2027-01-22 06:00:00');
        app(ExpireCredentials::class)->handle($doctor->id);
        AccessFixtures::signIn($this->manager);

        wp11b_status($doctor, 'reinstate');

        expect($doctor->refresh()->only(['status', 'is_bookable']))->toBe(['status' => 'approved', 'is_bookable' => false]);
    });
});

describe('hide', function (): void {
    it('takes the doctor off sale and leaves duty as it is', function (): void {
        Event::fake([DoctorScheduleClashFound::class, DoctorStatusChanged::class]);
        [$doctor, $held] = wp11b_atWork();
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-15 11:00', '2027-01-15 17:00');
        wp11b_seatOf($shift, $doctor)->transitionTo(DutyAvailability::Available, 'on duty', $doctor->user);

        wp11b_status($doctor, 'hide');

        expect($doctor->refresh()->only(['status', 'is_bookable', 'is_hidden']))->toBe(['status' => 'approved', 'is_bookable' => false, 'is_hidden' => true])
            ->and(CalendarFixtures::starts($doctor->id))->toBe([])
            ->and(wp11b_seatOf($shift, $doctor)->availability)->toBe('available')
            ->and(ReviewFixtures::notices($doctor->user_id))->toBe([])
            ->and(AccessFixtures::audits('doctor.hidden'))->toHaveCount(1);
        Event::assertDispatched(DoctorScheduleClashFound::class, fn (DoctorScheduleClashFound $e): bool => [$e->cause, $e->slotIds] === ['hidden', [$held]]);
        Event::assertNotDispatched(DoctorStatusChanged::class);

        wp11b_status($doctor, 'unhide', 'back from holiday');
        expect($doctor->refresh()->only(['is_bookable', 'is_hidden']))->toBe(['is_bookable' => true, 'is_hidden' => false])
            ->and(CalendarFixtures::state($held))->toBe(['held', 'open']);
    });
});

describe('mark as left', function (): void {
    it('is final: the seats, the plan, the roles and the free times go', function (): void {
        [$doctor, $held] = wp11b_atWork();
        CalendarFixtures::exception($doctor->id, 'extra_hours', '2027-01-20 09:00', '2027-01-20 10:00');
        CalendarFixtures::exception($doctor->id, 'leave', '2027-01-02 09:00', '2027-01-03 10:00');
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-25 09:00', '2027-01-25 15:00');
        $draft = CalendarFixtures::shift([$doctor->id], '2027-01-26 09:00', '2027-01-26 15:00', published: false);
        $past = CalendarFixtures::shift([$doctor->id], '2027-01-10 09:00', '2027-01-10 15:00');
        DB::table('duty_shifts')->where('id', $past)->update(['status' => 'closed', 'hourly_rate_taka' => 400]);
        $request = DutyShiftSwapRequest::factory()->create(['duty_shift_member_id' => wp11b_seatOf($shift, $doctor)->id]);
        $version = ReviewFixtures::version('duty_shifts', $shift);

        wp11b_status($doctor, 'mark_left', 'moved abroad');

        expect($doctor->refresh()->only(['status', 'is_bookable']))->toBe(['status' => 'left', 'is_bookable' => false])
            ->and(wp11b_seatOf($shift, $doctor))->toBeNull()
            ->and(wp11b_seatOf($draft, $doctor))->toBeNull()
            ->and(wp11b_seatOf($past, $doctor))->not->toBeNull()
            ->and($request->refresh()->only(['status', 'decided_reason']))->toBe(['status' => 'closed', 'decided_reason' => 'doctor left'])
            ->and(ReviewFixtures::version('duty_shifts', $shift))->not->toBe($version)
            ->and(DB::table('schedule_templates')->where('doctor_id', $doctor->id)->exists())->toBeFalse()
            ->and(DB::table('schedule_exceptions')->where('doctor_id', $doctor->id)->pluck('kind')->all())->toBe([])
            ->and(CalendarFixtures::starts($doctor->id))->toBe([])
            ->and(CalendarFixtures::state($held)[0])->toBe('held')
            ->and(DB::table('user_roles')->where('user_id', $doctor->user_id)->whereNull('revoked_at')->exists())->toBeFalse()
            ->and(AccessFixtures::audits('duty_member.removed'))->toHaveCount(2);
    });

    it('is refused while the doctor supervises a published shift that has not ended, with the list', function (string $from, string $to): void {
        $doctor = ReviewFixtures::doctor();
        $shift = CalendarFixtures::shift([], $from, $to);
        DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('role', 'supervisor')->update(['doctor_id' => $doctor->id]);
        try {
            wp11b_status($doctor, 'mark_left');
            $problem = null;
        } catch (DoctorProblem $e) {
            $problem = $e;
        }

        expect([$problem?->problem, $problem?->status])->toBe(['supervises_shifts', 409])
            ->and(array_column($problem->facts['shifts'], 'id'))->toBe([$shift])
            ->and(array_keys($problem->facts['shifts'][0]))->toBe(['id', 'starts_at', 'ends_at'])
            ->and($doctor->refresh()->status)->toBe('approved')
            ->and(wp11b_seatOf($shift, $doctor)?->role)->toBe('supervisor');
    })->with(['coming' => ['2027-01-25 09:00', '2027-01-25 15:00'], 'running now' => ['2027-01-15 09:00', '2027-01-15 15:00']]);

    it('goes through once another doctor supervises it, and never for a shift that is a draft, cancelled or over', function (array $shift, bool $handedOver): void {
        $doctor = ReviewFixtures::doctor();
        $id = CalendarFixtures::shift([], '2027-01-25 09:00', '2027-01-25 15:00', published: false);
        DB::table('duty_shift_members')->where('duty_shift_id', $id)->where('role', 'supervisor')->update(['doctor_id' => $doctor->id]);
        if ($shift !== []) {
            CalendarFixtures::publish($id);
            DB::table('duty_shifts')->where('id', $id)->update($shift);
        }
        if ($handedOver) {
            DB::table('duty_shift_members')->where('duty_shift_id', $id)->update(['doctor_id' => ReviewFixtures::doctor()->id]);
        }

        wp11b_status($doctor, 'mark_left');

        expect($doctor->refresh()->status)->toBe('left');
    })->with([
        'handed over' => [['status' => 'planned'], true],
        'a draft' => [[], false],
        'cancelled' => [['status' => 'cancelled', 'cancelled_at' => '2027-01-14 06:00:00+00', 'cancelled_by' => SystemActor::ID], false],
        'over' => [['starts_at' => '2027-01-13 03:00:00+00', 'ends_at' => '2027-01-13 09:00:00+00'], false],
    ]);

    it('is refused in the middle of an own shift', function (): void {
        $doctor = ReviewFixtures::doctor();
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-15 09:00', '2027-01-15 15:00');

        expect(ReviewFixtures::refusal(fn () => wp11b_status($doctor, 'mark_left')))->toBe(['on_shift_now', 409])
            ->and(wp11b_seatOf($shift, $doctor))->not->toBeNull()
            ->and($doctor->refresh()->status)->toBe('approved');
    });

    it('keeps the seat of a coming shift when its duty log has lines: it is evidence', function (): void {
        $doctor = ReviewFixtures::doctor();
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-15 13:00', '2027-01-15 19:00');
        $seat = wp11b_seatOf($shift, $doctor);
        $seat->transitionTo(DutyAvailability::Available, 'on duty', $doctor->user);

        wp11b_status($doctor, 'mark_left');

        expect($seat->refresh()->only(['role', 'availability']))->toBe(['role' => 'duty_doctor', 'availability' => 'off'])
            ->and($doctor->refresh()->status)->toBe('left');
    });

    it('is offered, now that the step that removes the data is there (group 3b)', function (): void {
        expect(SetDoctorStatus::OFFERED)->toBe(['suspend', 'reinstate', 'hide', 'unhide', 'mark_left']);
    });

    it('removes what was needed to work here, in the same moment, and keeps who signed', function (): void {
        $doctor = ReviewFixtures::doctor(values: ['bio_en' => 'I treat children.', 'contact_phone' => '+8801700000123', 'payout_account_enc' => '0123456789']);
        $name = $doctor->full_name;

        wp11b_status($doctor, 'mark_left');

        expect($doctor->refresh()->only(['full_name', 'status', 'bio_en', 'contact_phone', 'payout_account_enc', 'erased_at']))
            ->toBe(['full_name' => $name, 'status' => 'left', 'bio_en' => null, 'contact_phone' => null, 'payout_account_enc' => null, 'erased_at' => null])
            ->and(DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->count())->toBe(0)
            ->and(DB::table('doctor_consent_records')->where('doctor_id', $doctor->id)->count())->toBe(1)
            ->and(DB::table('deletion_logs')->where('data_type', 'doctors')->where('record_id', $doctor->id)->pluck('rule_key')->all())->toBe(['doctors.doctor.left']);
    });

    it('lets the doctor leave while a hold on the same number keeps the data, and the night job asks again', function (): void {
        $doctor = ReviewFixtures::doctor(values: ['bio_en' => 'I treat children.']);
        $patient = Erasing::patientWithTheNumberOf($doctor->user);
        LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $patient->id)->value('id')]);

        wp11b_status($doctor, 'mark_left');

        expect($doctor->refresh()->only(['status', 'bio_en']))->toBe(['status' => 'left', 'bio_en' => 'I treat children.'])
            ->and(LeftDoctorData::waiting())->toBe([$doctor->id]);
    });

    it('is undone as a whole when the removal fails', function (): void {
        $doctor = ReviewFixtures::doctor();
        DB::unprepared("CREATE FUNCTION wp11b_never() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''no removal''; END';
            CREATE TRIGGER wp11b_never BEFORE DELETE ON doctor_credentials FOR EACH ROW EXECUTE FUNCTION wp11b_never();");

        expect(fn () => wp11b_status($doctor, 'mark_left'))->toThrow(QueryException::class, 'no removal')
            ->and($doctor->refresh()->status)->toBe('approved');
    });
});

describe('who may, and when', function (): void {
    it('refuses a step that does not fit the state', function (array $values, string $action): void {
        $doctor = ReviewFixtures::doctor(values: $values);

        expect(ReviewFixtures::refusal(fn () => wp11b_status($doctor, $action)))->toBe(['status_not_possible', 409])
            ->and($doctor->refresh()->status)->toBe($values['status'] ?? 'approved');
    })->with([
        'suspend twice' => [['status' => 'suspended'], 'suspend'],
        'bring back a doctor at work' => [[], 'reinstate'],
        'show one who is not hidden' => [[], 'unhide'],
        'hide twice' => [['is_hidden' => true], 'hide'],
        'one who left' => [['status' => 'left'], 'reinstate'],
        'left twice' => [['status' => 'left'], 'mark_left'],
        'a word that is no step' => [[], 'approve'],
    ]);

    it('never touches an application', function (string $status): void {
        $doctor = ReviewFixtures::application($status);

        foreach (['suspend', 'reinstate', 'hide', 'mark_left'] as $action) {
            expect(ReviewFixtures::refusal(fn () => wp11b_status($doctor, $action)))->toBe(['status_not_possible', 409]);
        }
        expect($doctor->refresh()->status)->toBe($status);
    })->with(['draft', 'applied', 'under_review', 'changes_requested', 'rejected']);

    it('needs the key, a fresh confirmation, a reason, the version of the page, and another person', function (): void {
        $doctor = ReviewFixtures::doctor();

        expect(fn () => wp11b_status($doctor, 'suspend', by: AccessFixtures::actor(['FIN'])))->toThrow(AuthorizationException::class);
        expect(fn () => wp11b_status($doctor, 'suspend', by: AccessFixtures::actor(['ML'], stepUp: false)))->toThrow(AuthProblem::class);
        AccessFixtures::signIn($this->manager);
        expect(ReviewFixtures::refusal(fn () => wp11b_status($doctor, 'suspend', '  ')))->toBe(['reason_missing', 422])
            ->and(fn () => wp11b_status($doctor, 'suspend', version: 'W/"00000000000000000000000000000000"'))->toThrow(StaleWrite::class);

        DB::table('users')->where('id', $this->manager->id)->update(['phone_hash' => DB::raw("(SELECT phone_hash FROM users WHERE id = '{$doctor->user_id}')"), 'account_kind' => 'staff']);
        expect(ReviewFixtures::refusal(fn () => wp11b_status($doctor, 'suspend')))->toBe(['own_record', 403])
            ->and($doctor->refresh()->status)->toBe('approved');
    });
});
