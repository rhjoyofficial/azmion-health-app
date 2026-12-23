<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Actions\Roster\TickShifts;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Doctors\Jobs\ShiftTickJob;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\DoctorsOnDuty;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\RosterFixtures;

/*
 * The housekeeping of running shifts (plan-WP-11 decision 40). It writes down what the clock already decided: who is on duty
 * never waits for it.
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->duty2 = RosterFixtures::doctor(['DUT'], 'Early');
    $this->absent = RosterFixtures::doctor(['DUT'], 'Absent');
    $this->switch = fn ($doctor, DutyAvailability $to) => app(SetDutyStatus::class)->handle(RosterFixtures::login($doctor), $to);
});

it('starts a shift, closes it with every seat off and with the time each doctor went, and does nothing the second time', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty, $this->duty2, $this->absent]);
    app()->call([new ShiftTickJob, 'handle']);
    expect($shift->refresh()->status)->toBe('planned');

    $this->clock->set('2027-01-17 02:00:00');
    app()->call([new ShiftTickJob, 'handle']);
    expect($shift->refresh()->status)->toBe('active');
    ($this->switch)($this->duty, DutyAvailability::Available);
    ($this->switch)($this->duty2, DutyAvailability::Available);
    $this->clock->set('2027-01-17 04:30:00');
    ($this->switch)($this->duty2, DutyAvailability::Off);

    $this->clock->set('2027-01-17 06:03:00');
    Event::fake([DutyStatusChanged::class]);
    app()->call([new ShiftTickJob, 'handle']);
    $out = fn ($doctor): array => [RosterFixtures::seat($shift, $doctor)->availability, RosterFixtures::seat($shift, $doctor)->checked_out_at?->format('H:i')];

    expect($shift->refresh()->status)->toBe('closed')
        ->and($out($this->duty))->toBe(['off', '06:00'])
        ->and($out($this->duty2))->toBe(['off', '04:30'])
        ->and($out($this->absent))->toBe(['off', null])
        ->and(app(TickShifts::class)->handle())->toBe(0);
    Event::assertDispatchedTimes(DutyStatusChanged::class, 1);
    expect(AccessFixtures::audits('duty_shift.started'))->toHaveCount(1)
        ->and(AccessFixtures::audits('duty_shift.closed'))->toHaveCount(1);
});

it('copies the rate of the kind at the close, for a speciality its own rate, and a later change pays nobody twice', function (): void {
    $settings = app(SettingsService::class)->asSystem();
    $skin = CalendarFixtures::speciality();
    $settings->set('shifts.rate.instant_gp_hour_taka', 410, SettingScope::global(), 'Test');
    $settings->set('shifts.rate.speciality_hour_taka', 610, SettingScope::global(), 'Test');
    $settings->set('shifts.rate.speciality_hour_taka', 750, SettingScope::speciality($skin), 'Test');
    $settings->set('shifts.rate.chat_review_hour_taka', 310, SettingScope::global(), 'Test');
    $shift = fn (string $day, ShiftKind $kind, ?string $speciality = null) => RosterFixtures::live($this->boss, [$this->duty], "{$day} 08:00", "{$day} 12:00",
        ['kind' => $kind->value, 'speciality_id' => $speciality, 'rate_setting_key' => $kind->rateSettingKey()]);
    $shifts = [
        $shift('2027-01-17', ShiftKind::InstantGp),
        $shift('2027-01-18', ShiftKind::Speciality, CalendarFixtures::speciality()),
        $shift('2027-01-19', ShiftKind::Speciality, $skin),
        $shift('2027-01-20', ShiftKind::ChatReview),
    ];

    // The tick was off for days: every shift goes straight to closed.
    $this->clock->set('2027-01-21 00:00:00');
    expect(app(TickShifts::class)->handle())->toBe(4)
        ->and(array_map(fn ($one) => $one->refresh()->hourly_rate_taka, $shifts))->toBe([410, 610, 750, 310]);
    $settings->set('shifts.rate.instant_gp_hour_taka', 999, SettingScope::global(), 'Test');
    app(TickShifts::class)->handle();
    expect($shifts[0]->refresh()->hourly_rate_taka)->toBe(410);
});

it('blocks nobody when it stands still: who is on duty goes by the clock', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty]);
    $onDuty = fn (): array => array_column(app(DoctorsOnDuty::class)->now(ShiftKind::InstantGp), 'doctorId');

    $this->clock->set('2027-01-17 02:00:00');
    ($this->switch)($this->duty, DutyAvailability::Available);
    expect($shift->refresh()->status)->toBe('planned')->and($onDuty())->toBe([$this->duty->id]);
    $this->clock->set('2027-01-17 06:00:00');
    expect($shift->refresh()->status)->toBe('planned')->and($onDuty())->toBe([]);
});

it('ends an open swap request at the start, leaves drafts and cancelled shifts alone, and one bad shift holds up no other', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty]);
    $request = DutyShiftSwapRequest::factory()->create(['duty_shift_member_id' => RosterFixtures::seat($shift, $this->duty)->id]);
    $draft = RosterFixtures::draft($this->boss, [], '2027-01-16 08:00', '2027-01-16 12:00');
    // A guard that lets this one shift never become active stands for whatever may go wrong with one row.
    $bad = RosterFixtures::live(RosterFixtures::doctor(['SUP']), [], '2027-01-17 07:00', '2027-01-17 12:00');
    DB::unprepared("CREATE FUNCTION wp11e1_refuse() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''bad row''; END'");
    DB::unprepared("CREATE TRIGGER wp11e1_refuse BEFORE UPDATE OF status ON duty_shifts FOR EACH ROW WHEN (NEW.id = '{$bad->id}') EXECUTE FUNCTION wp11e1_refuse()");

    $this->clock->set('2027-01-17 02:00:00');
    expect(app(TickShifts::class)->handle())->toBe(1)
        ->and($shift->refresh()->status)->toBe('active')
        ->and($request->refresh()->status)->toBe('expired')
        ->and($draft->refresh()->status)->toBe('planned')
        ->and($bad->refresh()->status)->toBe('planned');
});
