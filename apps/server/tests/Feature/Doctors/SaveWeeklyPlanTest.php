<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\PreviewWeeklyPlan;
use App\Modules\Doctors\Actions\Schedule\SaveWeeklyPlan;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Support\CalendarChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * The save of a doctor's weekly plan and its preview (plan-WP-11 decisions 31, 32, 35, 38 and 39). Now is Friday 15 January
 * 2027, 12:00 in Dhaka; Sunday is the 17th. Two saves at the same moment are in Wp11DRaceTest.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = ScheduleFixtures::login($this->doctor);
    $this->actingAs($this->login);
});

/** @param list<array<string, mixed>> $blocks */
function wp11d_save(string $doctorId, array $blocks, string $from = '2027-01-15', ?User $actor = null, ?string $version = null, ?string $reason = null): array
{
    return app(SaveWeeklyPlan::class)->handle($doctorId, $from, $blocks, $version ?? (string) ScheduleFixtures::version($doctorId),
        $actor ?? User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id')), $reason);
}

it('makes the free times of the new plan and gives it the next version', function (): void {
    $answer = wp11d_save($this->doctor, [ScheduleFixtures::block(7, '09:00', '10:00'), ScheduleFixtures::block(7, '20:00', '20:30')]);

    expect($answer)->toMatchArray(['version' => 1, 'kept' => [], 'withdrawn' => 0])
        ->and($answer['made'])->toBe(15) // five Sundays to 15 February, three times each
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:30', '20:00'])
        ->and(ScheduleFixtures::version($this->doctor))->toBe(1);
});

it('ends what was valid the day before, drops what would have started later, and leaves the past alone', function (): void {
    CalendarFixtures::block($this->doctor, 1, '08:00', '09:00', values: ['valid_from' => '2026-01-01', 'valid_to' => '2026-12-31']);
    CalendarFixtures::block($this->doctor, 7, '09:00', '10:00');
    CalendarFixtures::block($this->doctor, 7, '12:00', '13:00', values: ['valid_from' => '2027-01-24', 'valid_to' => '2027-01-31']);
    CalendarFixtures::block($this->doctor, 2, '12:00', '13:00', values: ['valid_from' => '2027-02-01']);

    wp11d_save($this->doctor, [ScheduleFixtures::block(7, '15:00', '16:00')], '2027-01-24');

    expect(ScheduleFixtures::plan($this->doctor))->toBe([
        [7, '09:00', '10:00', '2009-01-01', '2027-01-23'],
        [1, '08:00', '09:00', '2026-01-01', '2026-12-31'],
        [7, '15:00', '16:00', '2027-01-24', null],
    ])
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:30'])
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-24'))->toBe(['15:00', '15:30']);
});

it('never moves a time a patient holds or has booked, lists it, and tells the others once', function (): void {
    wp11d_save($this->doctor, [ScheduleFixtures::block(7, '09:00', '11:00')]);
    $held = CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:00');
    $booked = CalendarFixtures::slotAt($this->doctor, '2027-01-17 10:00');
    $inside = CalendarFixtures::slotAt($this->doctor, '2027-01-17 10:30');
    CalendarFixtures::hold($held);
    CalendarFixtures::book($booked);
    CalendarFixtures::book($inside);
    $promises = array_map(CalendarFixtures::promise(...), [$held, $booked, $inside]);
    Event::fake([DoctorScheduleClashFound::class]);

    $answer = wp11d_save($this->doctor, [ScheduleFixtures::block(7, '10:30', '12:00')]);

    expect(array_column($answer['kept'], 'id'))->toBe([$held, $booked])
        ->and(array_map(CalendarFixtures::promise(...), [$held, $booked, $inside]))->toEqual($promises)
        ->and(array_map(CalendarFixtures::state(...), [$held, $booked, $inside]))->toBe([['held', 'void'], ['booked', 'void'], ['booked', 'open']])
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['11:00', '11:30']);
    Event::assertDispatchedTimes(DoctorScheduleClashFound::class, 1);
    Event::assertDispatched(fn (DoctorScheduleClashFound $event): bool => [$event->doctorId, $event->cause, $event->slotIds] === [$this->doctor, 'plan_edit', [$held, $booked]]);

    // The same day once more: the blocks of the first save go, the promises stay, and nobody is told again.
    $again = wp11d_save($this->doctor, [ScheduleFixtures::block(7, '10:30', '11:30')]);
    expect(array_column($again['kept'], 'id'))->toBe([$held, $booked])
        ->and(array_map(CalendarFixtures::promise(...), [$held, $booked, $inside]))->toEqual($promises);
    Event::assertDispatchedTimes(DoctorScheduleClashFound::class, 1);

    CalendarFixtures::release($held);
    expect(CalendarFixtures::state($held))->toBe(['void', 'void']);
});

it('refuses a page that is no longer the latest, and a page without a version', function (?string $sent): void {
    wp11d_save($this->doctor, [ScheduleFixtures::block(7, '09:00', '10:00')]);
    $before = ScheduleFixtures::rows($this->doctor);

    expect(fn () => app(SaveWeeklyPlan::class)->handle($this->doctor, '2027-01-15', [], $sent, $this->login))->toThrow(StaleWrite::class)
        ->and(ScheduleFixtures::rows($this->doctor))->toEqual($before);
})->with([['0'], ['2'], [null], ['*'], ['']]);

it('takes a day from today to the end of the horizon, as Dhaka counts days', function (): void {
    $refused = fn (string $day): ?string => AccessFixtures::problem(fn () => wp11d_save($this->doctor, [], $day));

    expect($refused('2027-01-14'))->toBe('day_out_of_range')
        ->and($refused('2027-02-16'))->toBe('day_out_of_range')
        ->and($refused('2027-02-15'))->toBeNull()
        ->and($refused('2027-01-15'))->toBeNull();

    $this->clock->set('2027-01-15 17:59:59');
    expect($refused('2027-01-15'))->toBeNull();
    $this->clock->set('2027-01-15 18:00:00');
    expect($refused('2027-01-15'))->toBe('day_out_of_range')
        ->and($refused('2027-02-16'))->toBeNull();
});

it('takes the doctor\'s own specialities only', function (): void {
    $other = CalendarFixtures::speciality();
    $before = ScheduleFixtures::rows($this->doctor);
    expect(AccessFixtures::problem(fn () => wp11d_save($this->doctor, [ScheduleFixtures::block(7, '09:00', '10:00', values: ['speciality_id' => $other])])))->toBe('not_own_speciality')
        ->and(ScheduleFixtures::rows($this->doctor))->toEqual($before);

    DB::table('doctor_specialities')->insert(['doctor_id' => $this->doctor, 'speciality_id' => $other, 'is_primary' => false]);
    CalendarFixtures::fee($other, 'audio');
    wp11d_save($this->doctor, [ScheduleFixtures::block(7, '09:00', '10:00', values: ['speciality_id' => $other])]);
    $slot = CalendarFixtures::promise(CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:00'));
    expect([$slot['speciality_id'], $slot['modes']])->toBe([$other, '{audio}']);
});

it('refuses hours over extra hours that are already there, across midnight too', function (string $from, string $to, array $block, bool $isRefused): void {
    CalendarFixtures::exception($this->doctor, 'extra_hours', $from, $to);
    $before = ScheduleFixtures::rows($this->doctor);

    $problem = AccessFixtures::problem(fn () => wp11d_save($this->doctor, [$block]));
    expect($problem)->toBe($isRefused ? 'overlaps_working_hours' : null);
    if ($isRefused) {
        expect(ScheduleFixtures::rows($this->doctor))->toEqual($before);
    }
})->with([
    'over a part' => ['2027-01-17 10:00', '2027-01-17 12:00', ScheduleFixtures::block(7, '09:00', '10:30'), true],
    'side by side' => ['2027-01-17 10:00', '2027-01-17 12:00', ScheduleFixtures::block(7, '09:00', '10:00'), false],
    'another weekday' => ['2027-01-17 10:00', '2027-01-17 12:00', ScheduleFixtures::block(1, '10:00', '12:00'), false],
    'the morning after the night' => ['2027-01-17 23:00', '2027-01-18 01:00', ScheduleFixtures::block(1, '00:30', '02:00'), true],
    'the evening before it' => ['2027-01-17 23:00', '2027-01-18 01:00', ScheduleFixtures::block(7, '22:00', '24:00'), true],
    'months ahead' => ['2027-06-20 10:00', '2027-06-20 12:00', ScheduleFixtures::block(7, '10:00', '11:00'), true],
]);

it('lets a plan pass over extra hours that are over', function (): void {
    CalendarFixtures::exception($this->doctor, 'extra_hours', '2027-01-15 08:00', '2027-01-15 09:00');
    expect(AccessFixtures::problem(fn () => wp11d_save($this->doctor, [ScheduleFixtures::block(5, '08:00', '09:00')])))->toBeNull();
});

it('makes the last consult of a day that ends at midnight', function (): void {
    wp11d_save($this->doctor, [ScheduleFixtures::block(7, '23:00', '24:00')]);
    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['23:00', '23:30']);
});

it('takes an empty plan: every free time goes', function (): void {
    wp11d_save($this->doctor, [ScheduleFixtures::block(7, '09:00', '10:00')]);
    $answer = wp11d_save($this->doctor, [], '2027-01-18');
    expect($answer['withdrawn'])->toBe(8)
        ->and(CalendarFixtures::starts($this->doctor))->toBe(['2027-01-17 09:00', '2027-01-17 09:30'])
        ->and(ScheduleFixtures::plan($this->doctor))->toBe([[7, '09:00', '10:00', '2027-01-15', '2027-01-17']]);
});

it('keeps the plan of a suspended doctor off sale and refuses one who left', function (): void {
    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
    wp11d_save($this->doctor, [ScheduleFixtures::block(7, '09:00', '10:00')]);
    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe([])
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17', 'blocked'))->toBe(['09:00', '09:30']);

    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'left']);
    $before = ScheduleFixtures::rows($this->doctor);
    expect(AccessFixtures::problem(fn () => wp11d_save($this->doctor, [])))->toBe('not_practising')
        ->and(ScheduleFixtures::rows($this->doctor))->toEqual($before);
});

it('writes who changed what: the plan before and after, and the reason of staff, who are told to the doctor', function (): void {
    ScheduleFixtures::notice(CalendarChange::NOTICE);
    wp11d_save($this->doctor, [ScheduleFixtures::block(7, '09:00', '10:00')]);
    expect(ScheduleFixtures::noticeCount($this->doctor, CalendarChange::NOTICE))->toBe(0);

    $staff = AccessFixtures::actor(['OPS']);
    wp11d_save($this->doctor, [ScheduleFixtures::block(1, '14:00', '15:00')], '2027-01-18', $staff, reason: 'The doctor asked by phone');

    [$own, $byStaff] = AccessFixtures::audits('schedule.plan_saved');
    expect([$own->subject_type, $own->subject_id, $own->reason, $byStaff->reason, $byStaff->actor_user_id])
        ->toBe(['doctor_calendars', $this->doctor, null, 'The doctor asked by phone', $staff->id]);
    $before = json_decode($byStaff->before, true);
    $after = json_decode($byStaff->after, true);
    expect($before['blocks'][0])->toMatchArray(['weekday' => 7, 'start' => '09:00', 'end' => '10:00', 'valid_to' => null])
        ->and($after['blocks'])->toHaveCount(1)
        ->and($after['blocks'][0])->toMatchArray(['weekday' => 1, 'start' => '14:00', 'valid_from' => '2027-01-18'])
        ->and($after)->toMatchArray(['effective_from' => '2027-01-18', 'version' => 2, 'kept_count' => 0])
        ->and(ScheduleFixtures::noticeCount($this->doctor, CalendarChange::NOTICE))->toBe(1);
});

it('previews with the numbers of the save and changes nothing', function (): void {
    wp11d_save($this->doctor, [ScheduleFixtures::block(7, '09:00', '11:00')]);
    CalendarFixtures::book(CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:00'));
    $new = [ScheduleFixtures::block(7, '10:00', '12:00'), ScheduleFixtures::block(1, '08:00', '09:00', 15)];
    $before = ScheduleFixtures::rows($this->doctor);
    Event::fake([DoctorScheduleClashFound::class]);

    $preview = app(PreviewWeeklyPlan::class)->handle($this->doctor, '2027-01-15', $new);
    expect(ScheduleFixtures::rows($this->doctor))->toEqual($before)
        ->and(DB::table('doctor_calendars')->where('doctor_id', $this->doctor)->value('version'))->toBe(1);
    Event::assertNotDispatched(DoctorScheduleClashFound::class);

    $saved = wp11d_save($this->doctor, $new);
    expect([$preview['removed'], $preview['added']])->toBe([$saved['withdrawn'], $saved['made']])
        ->and([$preview['removed'], $preview['added']])->toBe([9, 30])
        ->and($preview['kept'])->toEqual($saved['kept'])
        ->and($preview['kept'])->toHaveCount(1);

    // A refusal of the preview leaves nothing behind either.
    CalendarFixtures::exception($this->doctor, 'extra_hours', '2027-01-19 10:00', '2027-01-19 11:00');
    $before = ScheduleFixtures::rows($this->doctor);
    expect(AccessFixtures::problem(fn () => app(PreviewWeeklyPlan::class)->handle($this->doctor, '2027-01-15', [ScheduleFixtures::block(2, '10:00', '11:00')])))->toBe('overlaps_working_hours')
        ->and(ScheduleFixtures::rows($this->doctor))->toEqual($before);
});
