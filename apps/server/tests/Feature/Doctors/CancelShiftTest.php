<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Roster\CancelShift;
use App\Modules\Doctors\Actions\Roster\PublishShift;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\RosterFixtures;

/*
 * A published shift is called off before it starts (plan-WP-11 decision 40): nothing of it counts any more, the doctors'
 * own times come back, the open swap requests end and everybody is told.
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    $this->ops = AccessFixtures::actor(['OPS']);
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->cancel = fn (DutyShift $shift, ?string $version = null): DutyShift => app(CancelShift::class)->handle($this->ops, $shift, $version ?? RosterFixtures::version($shift), 'Eid holiday');
});

it('cancels: not live, the times come back, the request is closed, both doctors are told', function (): void {
    CalendarFixtures::everyDay($this->duty->id, '09:00', '11:00');
    DB::transaction(fn () => app(ReconcileSlots::class)->handle($this->duty->id));
    $shift = RosterFixtures::draft($this->boss, [$this->duty]);
    app(PublishShift::class)->handle($this->ops, $shift, true, RosterFixtures::version($shift), 'Ready');
    expect(CalendarFixtures::starts($this->duty->id, '2027-01-17'))->toBe([]);
    $request = DutyShiftSwapRequest::factory()->create(['duty_shift_member_id' => RosterFixtures::seat($shift, $this->duty)->id]);

    $cancelled = ($this->cancel)($shift->refresh());

    expect([$cancelled->status, $cancelled->isLive(), $cancelled->cancelled_by, $cancelled->cancel_reason])->toBe(['cancelled', false, $this->ops->id, 'Eid holiday'])
        ->and(CalendarFixtures::starts($this->duty->id, '2027-01-17'))->toBe(['09:00', '09:30', '10:00', '10:30'])
        ->and([$request->refresh()->status, $request->decided_reason])->toBe(['closed', 'shift cancelled'])
        ->and(RosterFixtures::notices($this->duty, 'doctor.shift_cancelled'))->toBe(1)
        ->and(RosterFixtures::notices($this->boss, 'doctor.shift_cancelled'))->toBe(1)
        ->and(AccessFixtures::audits('duty_shift.cancelled'))->toHaveCount(1);
    // The reason stays inside: the message holds the day and the hours only.
    expect(json_encode(DB::table('notifications')->get()))->not->toContain('Eid');
});

it('refuses a draft, a second cancel and a shift that has started, by the clock', function (): void {
    $draft = RosterFixtures::draft($this->boss, [$this->duty], '2027-01-18 08:00', '2027-01-18 12:00');
    $shift = RosterFixtures::live($this->boss, [$this->duty]);
    $late = RosterFixtures::live($this->boss, [$this->duty], '2027-01-19 08:00', '2027-01-19 12:00');
    ($this->cancel)($shift);

    expect(RosterFixtures::refused(fn () => ($this->cancel)($draft))[0])->toBe('not_published')
        ->and(RosterFixtures::refused(fn () => ($this->cancel)($shift))[0])->toBe('shift_cancelled');
    $this->clock->set('2027-01-19 02:00:00');
    expect($late->refresh()->status)->toBe('planned')
        ->and(RosterFixtures::refused(fn () => ($this->cancel)($late))[0])->toBe('shift_started');
});

it('is not for the supervisor of the shift', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty]);

    app(CancelShift::class)->handle(RosterFixtures::login($this->boss), $shift, RosterFixtures::version($shift), 'Mine');
})->throws(AuthorizationException::class);
