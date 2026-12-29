<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Roster\AddShiftMember;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Actions\Roster\TickShifts;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Models\DutyShift;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\RosterFixtures;

/*
 * A seat that ended while the shift ran (plan-WP-11 decision 45, review F10): only a planner opens it again, and every
 * stretch of duty stays countable, because pay is counted from duty_status_events and never from the seat.
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    $this->ops = AccessFixtures::actor(['OPS']);
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->shift = RosterFixtures::live($this->boss, [$this->duty]); // 08:00 to 12:00 in Dhaka
    $this->bossLogin = RosterFixtures::login($this->boss);
});

/** On duty from 09:00, taken off at 10:00. */
function wp11e1s_end(): void
{
    test()->clock->set('2027-01-17 03:00:00');
    app(SetDutyStatus::class)->handle(RosterFixtures::login(test()->duty), DutyAvailability::Available);
    test()->clock->set('2027-01-17 04:00:00');
    $shift = test()->shift;
    app(RemoveShiftMember::class)->handle(test()->ops, $shift, RosterFixtures::seat($shift, test()->duty), RosterFixtures::version($shift), 'Ill');
}

/**
 * How WP-13 counts the hours of a seat: from each move out of `off` to the next move into it.
 *
 * @return list<int> the minutes of each stretch
 */
function wp11e1s_stretches(string $memberId): array
{
    $minutes = [];
    $since = null;
    foreach (DB::table('duty_status_events')->where('duty_shift_member_id', $memberId)->orderBy('changed_at')->orderBy('id')->get() as $event) {
        if ($event->to_status !== 'off') {
            $since ??= strtotime($event->changed_at);
        } elseif ($since !== null) {
            $minutes[] = intdiv(strtotime($event->changed_at) - $since, 60);
            $since = null;
        }
    }

    return $minutes;
}

it('does not let a supervisor open an ended seat again', function (): void {
    $before = DutyShift::query()->findOrFail($this->shift->id);
    wp11e1s_end();
    $added = count(AccessFixtures::audits('duty_member.added'));
    $told = RosterFixtures::notices($this->duty, 'doctor.shift_published');

    // The shift as it was read before the seat ended: what counts is the row under the lock.
    $add = fn () => app(AddShiftMember::class)->handle($this->bossLogin, $before, $this->duty->id, MemberRole::DutyDoctor, RosterFixtures::version($before), null);

    expect(RosterFixtures::refused($add)[0])->toBe('seat_ended')
        ->and(RosterFixtures::seat($this->shift, $this->duty)->checked_out_at->toIso8601String())->toBe('2027-01-17T04:00:00+00:00')
        ->and(AccessFixtures::audits('duty_member.added'))->toHaveCount($added)
        ->and(RosterFixtures::notices($this->duty, 'doctor.shift_published'))->toBe($told)
        ->and(__('roster.problem.seat_ended'))->not->toBe(__('roster.problem.already_on_shift'));
});

it('does not let a supervisor bring back the supervisor who was replaced', function (): void {
    $old = RosterFixtures::doctor(['SUP', 'DUT'], 'Old');
    $shift = RosterFixtures::live($old, [$this->duty], '2027-01-18 08:00', '2027-01-18 12:00');
    $this->clock->set('2027-01-18 03:00:00');
    app(SetDutyStatus::class)->handle(RosterFixtures::login($old), DutyAvailability::Available);
    app(AddShiftMember::class)->handle($this->ops, $shift, $this->boss->id, MemberRole::Supervisor, RosterFixtures::version($shift), 'Ill');

    $add = fn () => app(AddShiftMember::class)->handle($this->bossLogin, $shift, $old->id, MemberRole::DutyDoctor, RosterFixtures::version($shift), null);
    expect(RosterFixtures::refused($add)[0])->toBe('seat_ended');
});

it('still lets a supervisor add a doctor who never had a seat, or whose seat left no history', function (): void {
    $new = RosterFixtures::doctor(['DUT'], 'New');
    $add = fn (string $doctorId) => app(AddShiftMember::class)->handle($this->bossLogin, $this->shift, $doctorId, MemberRole::DutyDoctor, RosterFixtures::version($this->shift), null);

    expect($add($new->id)->checked_out_at)->toBeNull();
    app(RemoveShiftMember::class)->handle($this->ops, $this->shift, RosterFixtures::seat($this->shift, $new), RosterFixtures::version($this->shift), 'Not needed');
    expect($add($new->id)->checked_out_at)->toBeNull();
});

it('keeps the first stretch of duty countable after a planner opened the seat again', function (): void {
    wp11e1s_end(); // 09:00 to 10:00
    $seat = RosterFixtures::seat($this->shift, $this->duty);
    expect(wp11e1s_stretches($seat->id))->toBe([60]);

    $this->clock->set('2027-01-17 04:30:00');
    app(AddShiftMember::class)->handle($this->ops, $this->shift, $this->duty->id, MemberRole::DutyDoctor, RosterFixtures::version($this->shift), 'Well again');
    expect(RosterFixtures::seat($this->shift, $this->duty)->id)->toBe($seat->id)
        ->and(wp11e1s_stretches($seat->id))->toBe([60]);

    $this->clock->set('2027-01-17 05:15:00');
    app(SetDutyStatus::class)->handle(RosterFixtures::login($this->duty), DutyAvailability::Available); // 11:15 to the end
    $this->clock->set('2027-01-17 06:00:00');
    app(TickShifts::class)->handle();

    $seat->refresh();
    expect(wp11e1s_stretches($seat->id))->toBe([60, 45])
        // The seat itself knows only the first check in and the last check out: 180 minutes, the pause included. Never pay from it.
        ->and((int) $seat->checked_in_at->diffInMinutes($seat->checked_out_at))->toBe(180);
});
