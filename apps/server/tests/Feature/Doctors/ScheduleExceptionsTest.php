<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\AddScheduleException;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Actions\Schedule\RemoveScheduleException;
use App\Modules\Doctors\Enums\ExceptionKind;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Support\CalendarChange;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * Leave, breaks, extra hours and times blocked by staff (plan-WP-11 decisions 32, 35 and 39). Now is Friday 15 January 2027,
 * 12:00 in Dhaka; the doctor works on Sundays 09:00 to 11:00, and Sunday is the 17th.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = ScheduleFixtures::login($this->doctor);
    $this->actingAs($this->login);
    CalendarFixtures::block($this->doctor, 7, '09:00', '11:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($this->doctor));
});

/** @param array<string, mixed> $values */
function wp11d_add(string $doctorId, ExceptionKind $kind, string $from, string $to, User $actor, array $values = [], ?string $reason = null): array
{
    return app(AddScheduleException::class)->handle($doctorId, ScheduleFixtures::exception($kind, $from, $to, $values), $actor, $reason);
}

it('saves a leave with patients inside: the free times go, the consults stand, are listed and are told', function (): void {
    CalendarFixtures::hold($held = CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:00'));
    CalendarFixtures::book($booked = CalendarFixtures::slotAt($this->doctor, '2027-01-17 10:00'));
    $promises = array_map(CalendarFixtures::promise(...), [$held, $booked]);
    Event::fake([DoctorScheduleClashFound::class]);

    $answer = wp11d_add($this->doctor, ExceptionKind::Leave, '2027-01-17 00:00', '2027-01-18 00:00', $this->login);

    expect(array_column($answer['kept'], 'id'))->toBe([$held, $booked])
        ->and([$answer['version'], $answer['withdrawn']])->toBe([1, 2])
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe([])
        ->and(array_map(CalendarFixtures::promise(...), [$held, $booked]))->toEqual($promises);
    Event::assertDispatched(fn (DoctorScheduleClashFound $event): bool => [$event->cause, $event->slotIds] === ['leave', [$held, $booked]]);

    $back = app(RemoveScheduleException::class)->handle($this->doctor, $answer['exception']->id, $this->login);
    expect([$back['version'], $back['kept'], $back['made']])->toBe([2, [], 2])
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:30', '10:30'])
        ->and(DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->exists())->toBeFalse();
    CalendarFixtures::release($held);
    expect(CalendarFixtures::state($held))->toBe(['open', 'open']);
});

it('tells a leave over a consult that stood outside the hours already: now the doctor is away', function (): void {
    CalendarFixtures::book($booked = CalendarFixtures::slotAt($this->doctor, '2027-01-17 10:00'));
    DB::table('schedule_templates')->where('doctor_id', $this->doctor)->delete();
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($this->doctor));
    Event::fake([DoctorScheduleClashFound::class]);

    wp11d_add($this->doctor, ExceptionKind::Leave, '2027-01-24 00:00', '2027-01-25 00:00', $this->login);
    Event::assertNotDispatched(DoctorScheduleClashFound::class);
    wp11d_add($this->doctor, ExceptionKind::Leave, '2027-01-17 10:15', '2027-01-17 12:00', $this->login);
    Event::assertDispatched(fn (DoctorScheduleClashFound $event): bool => [$event->cause, $event->slotIds] === ['leave', [$booked]]);
});

it('names the cause: a break is an absence, a block of staff is one of its own', function (ExceptionKind $kind, string $cause): void {
    CalendarFixtures::hold(CalendarFixtures::slotAt($this->doctor, '2027-01-17 10:00'));
    Event::fake([DoctorScheduleClashFound::class]);
    $actor = $kind === ExceptionKind::Blocked ? AccessFixtures::actor(['OPS']) : $this->login;
    wp11d_add($this->doctor, $kind, '2027-01-17 10:00', '2027-01-17 10:30', $actor, reason: 'x');
    Event::assertDispatched(fn (DoctorScheduleClashFound $event): bool => $event->cause === $cause);
})->with([[ExceptionKind::Break, 'leave'], [ExceptionKind::Blocked, 'blocked']]);

it('adds extra hours beside the working hours and never over them, nor over other extra hours', function (string $from, string $to, ?string $problem): void {
    wp11d_add($this->doctor, ExceptionKind::ExtraHours, '2027-01-17 18:00', '2027-01-17 19:00', $this->login);
    $before = ScheduleFixtures::rows($this->doctor);

    expect(AccessFixtures::problem(fn () => wp11d_add($this->doctor, ExceptionKind::ExtraHours, $from, $to, $this->login)))->toBe($problem);
    if ($problem !== null) {
        expect(ScheduleFixtures::rows($this->doctor))->toEqual($before);
    }
})->with([
    'after the block' => ['2027-01-17 11:00', '2027-01-17 12:00', null],
    'a part of the block' => ['2027-01-17 10:30', '2027-01-17 12:00', 'overlaps_working_hours'],
    'around the block' => ['2027-01-17 08:00', '2027-01-17 12:00', 'overlaps_working_hours'],
    'other extra hours' => ['2027-01-17 18:30', '2027-01-17 19:30', 'overlaps_working_hours'],
    'after other extra hours' => ['2027-01-17 19:00', '2027-01-17 20:00', null],
    'from the night before into the block' => ['2027-01-16 23:00', '2027-01-17 09:30', 'overlaps_working_hours'],
    'a Monday' => ['2027-01-18 09:00', '2027-01-18 11:00', null],
]);

it('puts the times of extra hours on sale with their own length and kind', function (): void {
    $answer = wp11d_add($this->doctor, ExceptionKind::ExtraHours, '2027-01-16 20:00', '2027-01-16 21:00', $this->login, ['slot_minutes' => 20, 'modes' => ['audio']]);
    $slot = CalendarFixtures::promise(CalendarFixtures::slotAt($this->doctor, '2027-01-16 20:20'));
    expect($answer['made'])->toBe(3)->and($slot['modes'])->toBe('{audio}');
});

it('starts nothing in the past, not even now', function (): void {
    $add = fn (string $from): ?string => AccessFixtures::problem(fn () => wp11d_add($this->doctor, ExceptionKind::Leave, $from, '2027-01-16 00:00', $this->login));
    expect($add('2027-01-15 11:59'))->toBe('starts_in_past')
        ->and($add('2027-01-15 12:00'))->toBe('starts_in_past')
        ->and($add('2027-01-15 12:01'))->toBeNull();
});

it('takes the same leave once, and no more entries than a page can show', function (): void {
    wp11d_add($this->doctor, ExceptionKind::Leave, '2027-01-17 00:00', '2027-01-18 00:00', $this->login);
    expect(AccessFixtures::problem(fn () => wp11d_add($this->doctor, ExceptionKind::Leave, '2027-01-17 00:00', '2027-01-18 00:00', $this->login)))->toBe('already_there')
        ->and(AccessFixtures::problem(fn () => wp11d_add($this->doctor, ExceptionKind::Break, '2027-01-17 00:00', '2027-01-18 00:00', $this->login)))->toBeNull();

    foreach (range(1, AddScheduleException::MAX_COMING - 2) as $n) {
        CalendarFixtures::exception($this->doctor, 'break', '2028-01-01 00:00', sprintf('2028-01-02 %02d:%02d', intdiv($n, 60), $n % 60));
    }
    expect(AccessFixtures::problem(fn () => wp11d_add($this->doctor, ExceptionKind::Leave, '2027-03-01 00:00', '2027-03-02 00:00', $this->login)))->toBe('too_many');
});

it('ends a leave that is running and leaves one that is over alone', function (): void {
    $answer = wp11d_add($this->doctor, ExceptionKind::Leave, '2027-01-17 09:00', '2027-01-17 10:30', $this->login);
    $this->clock->set('2027-01-17 03:40:00'); // 09:40 in Dhaka
    app(RemoveScheduleException::class)->handle($this->doctor, $answer['exception']->id, $this->login);
    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['10:00', '10:30']);

    $over = CalendarFixtures::exception($this->doctor, 'leave', '2027-01-16 09:00', '2027-01-17 09:40');
    $before = ScheduleFixtures::rows($this->doctor);
    expect(AccessFixtures::problem(fn () => app(RemoveScheduleException::class)->handle($this->doctor, $over, $this->login)))->toBe('not_removable')
        ->and(ScheduleFixtures::rows($this->doctor))->toEqual($before);
});

it('lets staff alone block a time and lift it, with a reason and a notice', function (): void {
    ScheduleFixtures::notice(CalendarChange::NOTICE);
    expect(AccessFixtures::problem(fn () => wp11d_add($this->doctor, ExceptionKind::Blocked, '2027-01-17 09:00', '2027-01-17 10:00', $this->login)))->toBe('staff_only');

    $staff = AccessFixtures::actor(['OPS']);
    $answer = wp11d_add($this->doctor, ExceptionKind::Blocked, '2027-01-17 09:00', '2027-01-17 10:00', $staff, ['note' => 'Complaint MARKER-NOTE'], 'A complaint is open');
    $id = $answer['exception']->id;
    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['10:00', '10:30'])
        ->and($answer['exception']->created_by)->toBe($staff->id)
        ->and(AccessFixtures::problem(fn () => app(RemoveScheduleException::class)->handle($this->doctor, $id, $this->login)))->toBe('not_removable');

    app(RemoveScheduleException::class)->handle($this->doctor, $id, $staff, 'The complaint is closed');
    [$added] = AccessFixtures::audits('schedule.exception_added');
    [$removed] = AccessFixtures::audits('schedule.exception_removed');
    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:30', '10:00', '10:30'])
        ->and([$added->subject_id, $added->reason, $removed->subject_id, $removed->reason])->toBe([$id, 'A complaint is open', $id, 'The complaint is closed'])
        ->and(json_decode($added->after, true))->toMatchArray(['kind' => 'blocked', 'has_note' => true, 'withdrawn_count' => 2])
        ->and(json_decode($removed->before, true))->toMatchArray(['kind' => 'blocked', 'has_note' => true])
        ->and($added->after.$removed->before)->not->toContain('"note"')->not->toContain('MARKER-NOTE')
        ->and(ScheduleFixtures::noticeCount($this->doctor, CalendarChange::NOTICE))->toBe(2);
});

it('does not find the entry of another doctor', function (): void {
    $other = CalendarFixtures::doctor();
    $foreign = CalendarFixtures::exception($other, 'leave', '2027-01-17 09:00', '2027-01-17 10:00');
    expect(fn () => app(RemoveScheduleException::class)->handle($this->doctor, $foreign, $this->login))->toThrow(ModelNotFoundException::class)
        ->and(DB::table('schedule_exceptions')->where('id', $foreign)->exists())->toBeTrue();
});
