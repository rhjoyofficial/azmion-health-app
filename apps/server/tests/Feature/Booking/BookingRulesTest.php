<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\RefundRule;
use App\Modules\Booking\Support\RefundShare;
use App\Modules\Doctors\Support\CannotCome;
use App\Modules\Doctors\Support\FreeSlots;
use App\Modules\Support\Actions\DangerSignsNow;
use App\Modules\Support\Actions\EmergencyHelp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * The questions that more than one group asks and that have one answer (plan-WP-12 decisions 6, 9, 12, 29, 31 and 49): what
 * comes back, can the doctor come, which times are free, may this doctor read, whom to tell, what to ask and whom to call.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    $this->doctor = CalendarFixtures::doctor();
});

describe('what a cancel gives back', function (): void {
    /** @param list<array{0: string, 1: string, 2: string}> $moves [cause, old start, moved at] */
    function wp12a_share(string $now, array $moves = [], bool $doctorOut = false): RefundShare
    {
        $booking = new Booking(['scheduled_start' => '2027-01-20 10:00:00+00', 'fee_taka' => 501, 'rules' => [
            'fullRefundHours' => 24, 'lateRefundBp' => 5000, 'lastHours' => 6, 'maxMoves' => 2, 'doctorNoShowBp' => 10000,
            'queueTimeoutBp' => 10000, 'patientFeeKeptBp' => 10000, 'patientGraceMinutes' => 10, 'doctorGraceMinutes' => 10,
        ]]);
        $rows = array_map(fn (array $move): BookingMove => new BookingMove(['cause' => $move[0], 'from_start' => $move[1], 'moved_at' => $move[2]]), $moves);

        return RefundRule::patientCancels($booking, $rows, CarbonImmutable::parse($now), $doctorOut);
    }

    it('goes by the hours before the start, to the second', function (string $now, int $bp): void {
        expect(wp12a_share($now)->bp)->toBe($bp);
    })->with([
        'two days' => ['2027-01-18 10:00:00Z', 10000], 'exactly 24 hours' => ['2027-01-19 10:00:00Z', 10000], 'a second later' => ['2027-01-19 10:00:01Z', 5000],
        'exactly 6 hours' => ['2027-01-20 04:00:00Z', 5000], 'in the last 6 hours' => ['2027-01-20 04:00:01Z', 0],
    ]);

    it('never gives more than the late share after a late move by the patient', function (string $cause, string $movedAt, int $bp): void {
        expect(wp12a_share('2027-01-17 10:00:00Z', [[$cause, '2027-01-17 12:00:00+00', $movedAt]])->bp)->toBe($bp);
    })->with([
        'moved 5 hours before the old start' => ['patient', '2027-01-17 07:00:00+00', 5000],
        'moved two days before' => ['patient', '2027-01-15 07:00:00+00', 10000],
        'moved because the doctor could not come' => ['doctor_out', '2027-01-17 07:00:00+00', 10000],
    ]);

    it('gives everything when the doctor cannot come, at any hour, and rounds half a taka up', function (): void {
        $share = wp12a_share('2027-01-20 09:59:00Z', [['patient', '2027-01-17 12:00:00+00', '2027-01-17 11:00:00+00']], doctorOut: true);

        expect([$share->bp, $share->reason->value])->toBe([10000, 'doctor_unavailable'])
            ->and(RefundShare::takaOf(501, 5000))->toBe(251)
            ->and(RefundShare::takaOf(500, 0))->toBe(0);
    });
});

describe('can the doctor of this time come', function (): void {
    it('is decided by the cause', function (Closure $cause, bool $out): void {
        $slotId = BookingFixtures::slot($this->doctor, '2027-01-20 09:00');
        CalendarFixtures::hold($slotId);
        $cause($this->doctor);

        expect(app(CannotCome::class)->is($slotId))->toBe($out);
    })->with([
        'nothing happened' => [fn (string $id): null => null, false],
        'suspended' => [fn (string $id): int => DB::table('doctors')->where('id', $id)->update(['status' => 'suspended', 'is_bookable' => false]), true],
        'left' => [fn (string $id): int => DB::table('doctors')->where('id', $id)->update(['status' => 'left', 'is_bookable' => false]), true],
        'a leave over the time' => [fn (string $id): string => CalendarFixtures::exception($id, 'leave', '2027-01-20 08:00', '2027-01-20 12:00'), true],
        'a leave that ends as the time begins' => [fn (string $id): string => CalendarFixtures::exception($id, 'leave', '2027-01-20 08:00', '2027-01-20 09:00'), false],
        'a block by the staff' => [fn (string $id): string => CalendarFixtures::exception($id, 'blocked', '2027-01-20 08:00', '2027-01-20 12:00'), true],
        'hidden from the list' => [fn (string $id): int => DB::table('doctors')->where('id', $id)->update(['is_bookable' => false]), false],
        'a mark of the reconcile alone' => [fn (string $id): int => DB::table('slots')->where('doctor_id', $id)->update(['release_to' => 'blocked']), false],
    ]);

    it('looks at the day of the time, not at today, for the registration', function (): void {
        $doctor = CalendarFixtures::doctor(validUntil: '2027-01-20');
        [$last, $after] = [BookingFixtures::slot($doctor, '2027-01-20 21:00'), BookingFixtures::slot($doctor, '2027-01-21 09:00')];

        expect(app(CannotCome::class)->among([$last, $after]))->toBe([$after])->and(app(CannotCome::class)->among([]))->toBe([]);
    });
});

it('offers only times that can still be paid for, of this type, within the days that can be booked', function (): void {
    $this->clock->set('2027-01-17 02:50:00');
    $soon = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
    $next = BookingFixtures::slot($this->doctor, '2027-01-17 09:30');
    $video = BookingFixtures::slot($this->doctor, '2027-01-17 10:00', modes: '{video}');
    $held = BookingFixtures::slot($this->doctor, '2027-01-17 11:00');
    BookingFixtures::slot($this->doctor, '2028-01-17 11:00');
    CalendarFixtures::hold($held);
    $free = fn (?string $mode = null): array => array_column(app(FreeSlots::class)
        ->of($this->doctor, DhakaTime::fromDhaka('2027-01-17 00:00'), DhakaTime::fromDhaka('2029-01-01 00:00'), $mode), 'slotId');

    // 08:50 in Dhaka: a hold of 10 minutes ends as the first time begins.
    expect($free())->toBe([$next, $video])->and($free('audio'))->toBe([$next])->and($free())->not->toContain($soon);
    DB::table('doctors')->where('id', $this->doctor)->update(['is_bookable' => false]);
    expect($free())->toBe([]);
});

it('lets the doctor of the booking read in the states of decision 6 and nobody else', function (string $status, bool $may): void {
    $booking = Booking::factory()->make(['id' => (string) Str::uuid7(), 'doctor_id' => $this->doctor, 'slot_id' => null, 'status' => $status, 'scheduled_start' => $this->clock->now()]);
    $access = app(BookingAccess::class);

    expect($access->doctorMayRead($this->doctor, $booking))->toBe($may)
        ->and($access->doctorMayRead((string) Str::uuid7(), $booking))->toBeFalse();
})->with([
    ['pending_payment', false], ['confirmed', true], ['in_queue', false], ['assigned', true], ['in_call', true],
    ['cancelled', false], ['rescheduled', false], ['no_show_patient', false], ['no_show_doctor', false], ['expired', false],
]);

it('closes a finished consult to its doctor after the window of the setting', function (): void {
    $booking = Booking::factory()->instant()->create(['doctor_id' => $this->doctor, 'status' => 'completed', 'scheduled_start' => null, 'created_at' => $this->clock->now()]);
    $days = app(SettingsService::class)->int('access.consult_window_days');
    $this->clock->advance("{$days} days");
    expect(app(BookingAccess::class)->doctorMayRead($this->doctor, $booking))->toBeTrue();
    $this->clock->advance('1 second');
    expect(app(BookingAccess::class)->doctorMayRead($this->doctor, $booking))->toBeFalse();
});

it('tells the person and the caregivers with the scope, as it stands at that moment', function (): void {
    [$user, $person] = BookingFixtures::signedUp();
    $with = BookingFixtures::caregiver($person, ['bookings']);
    BookingFixtures::caregiver($person, ['consults']);
    [$shared] = BookingFixtures::signedUp();
    PeopleFixtures::share($person, $shared, ['bookings']);
    $side = fn (): array => app(PersonSide::class)->userIds($person->id, Scope::Bookings);

    expect($side())->toEqualCanonicalizing([$user->id, $with->id]);
    DB::table('access_grants')->where('grantee_id', $with->id)->update(['revoked_at' => '2027-01-15 05:59+00']);
    expect($side())->toBe([$user->id]);
});

describe('danger signs and help', function (): void {
    it('asks by age and sex, and asks more when it does not know', function (?int $age, ?string $sex, array $groups): void {
        RuleSetFixtures::activeSet(RuleSetKind::DangerSigns, array_map(fn (string $group): array => ['applies_to' => $group, 'code' => "code_{$group}"], ['all', 'child', 'adult', 'elderly', 'pregnancy']));
        $list = app(DangerSignsNow::class)->handle($age, $sex);

        expect(array_column($list['signs'], 'code'))->toEqualCanonicalizing(array_map(fn (string $group): string => "code_{$group}", $groups));
    })->with([
        'a boy of 5' => [5, 'male', ['all', 'child']], 'a girl of 12' => [12, 'female', ['all', 'child', 'pregnancy']],
        'a woman of 30' => [30, 'female', ['all', 'adult', 'pregnancy']], 'a man of 70' => [70, 'male', ['all', 'adult', 'elderly']],
        'nothing known' => [null, null, ['all', 'child', 'adult', 'elderly', 'pregnancy']],
    ]);

    it('has no list when none is published, and still knows that there was one', function (): void {
        DB::table('rule_sets')->where('kind', RuleSetKind::DangerSigns->value)->update(['status' => 'retired']);

        expect(app(DangerSignsNow::class)->handle(30, 'female'))->toBeNull()->and(app(DangerSignsNow::class)->everPublished())->toBeTrue();
    });

    it('always knows 999, without one row in the database', function (): void {
        DB::table('rule_sets')->whereIn('kind', [RuleSetKind::Helplines->value, RuleSetKind::Hospitals->value])->update(['status' => 'retired']);

        expect(app(EmergencyHelp::class)->handle())->toBe(['number' => '999', 'helplines' => [], 'hospitals' => []])
            ->and(app(EmergencyHelp::class)->handle((string) Str::uuid7())['number'])->toBe('999');
    });

    it('names the hospitals of the place, those with an emergency room first', function (): void {
        $upazila = BookingFixtures::upazila();
        RuleSetFixtures::activeSet(RuleSetKind::Hospitals, [
            ['upazila_id' => $upazila, 'name_en' => 'Without', 'has_emergency' => false, 'sort' => 1],
            ['upazila_id' => $upazila, 'name_en' => 'With', 'has_emergency' => true, 'sort' => 2],
        ]);

        expect(array_column(app(EmergencyHelp::class)->handle($upazila)['hospitals'], 'nameEn'))->toBe(['With', 'Without']);
    });
});
