<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\EscalateOverdueAlerts;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Events\CriticalAlertEscalated;
use App\Modules\Vault\Events\CriticalAlertRaised;
use App\Modules\Vault\Jobs\TellCriticalAlertJob;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertNotices;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\EscalationReason;
use App\Modules\Vault\Support\NewValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AlertFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;

/* plan-WP-18 decisions 28, 30 and 31: a dangerous value comes before the doctors on duty, once for each danger. */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->alerts = fn (): array => CriticalAlert::query()->orderBy('raised_at')->orderBy('id')->get()->all();
});

it('gives the alert to the shift that runs, and tells every doctor who is there, with nothing clinical', function (): void {
    Event::fake([CriticalAlertRaised::class, CriticalAlertEscalated::class]);
    [$shift, $doctor] = AlertFixtures::duty();
    $second = AlertFixtures::also($shift);
    $away = AlertFixtures::also($shift, 'Third Doctor');
    QueueFixtures::seats($shift, 'off', Doctor::query()->where('user_id', $away->id)->sole());

    $alert = AlertFixtures::danger($this->user, $this->person)->refresh();

    expect($alert->only(['duty_shift_id', 'assigned_doctor_id', 'escalation', 'patient_sms_at', 'nobody_told_at']))->toBe([
        'duty_shift_id' => $shift->id, 'assigned_doctor_id' => null, 'escalation' => null, 'patient_sms_at' => null, 'nobody_told_at' => null,
    ])->and($alert->raised_at->equalTo($this->clock->now()))->toBeTrue()
        ->and(AlertFixtures::told(AlertNotices::WAITING))->toEqualCanonicalizing([$doctor->id, $second->id])
        ->and(AlertFixtures::told(AlertNotices::ESCALATED))->toBe([]);
    foreach (Notification::query()->where('template_key', AlertNotices::WAITING)->get() as $notice) {
        // Not even whom it is about: the page of the notices would show the name.
        expect($notice->person_id)->toBeNull()->and("{$notice->title} {$notice->body_enc}")->not->toContain($this->person->display_name, '30', 'lucose', 'ugar');
    }
    Event::assertDispatched(fn (CriticalAlertRaised $event): bool => $event->alertId === $alert->id && $event->dutyShiftId === $shift->id);
    Event::assertNotDispatched(CriticalAlertEscalated::class);
});

it('is born escalated when nobody is on duty, and the patient hears at once', function (Closure $arrange): void {
    Event::fake([CriticalAlertRaised::class, CriticalAlertEscalated::class]);
    $arrange();
    $alert = AlertFixtures::danger($this->user, $this->person)->refresh();

    expect($alert->only(['duty_shift_id', 'escalation']))->toBe(['duty_shift_id' => null, 'escalation' => 'no_shift'])
        ->and($alert->escalated_at?->equalTo($alert->raised_at))->toBeTrue()->and($alert->patient_sms_at)->not->toBeNull()
        ->and(AlertFixtures::told(AlertNotices::ESCALATED))->toBe([$this->user->id])->and(AlertFixtures::texted())->toBe([$this->user->id])
        ->and(AlertFixtures::told(AlertNotices::WAITING))->toBe([]);
    Event::assertDispatched(fn (CriticalAlertEscalated $event): bool => $event->alertId === $alert->id && $event->reason === EscalationReason::NoShift);
    Event::assertNotDispatched(CriticalAlertRaised::class);
})->with([
    'no shift' => [fn () => null],
    'a shift where everybody is off' => [fn () => QueueFixtures::seats(AlertFixtures::duty()[0], 'off')],
]);

it('lets a second value join an alert that still waits, and tells the doctors again', function (): void {
    [, $doctor] = AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    $this->clock->advance('14 minutes');
    [$saved] = AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', '35'));

    expect($saved->alert?->id)->toBe($alert->id)->and(($this->alerts)())->toHaveCount(1)
        ->and($saved->value->refresh()->only(['is_critical', 'danger_check', 'folded_into_alert_id']))->toBe(['is_critical' => true, 'danger_check' => 'checked', 'folded_into_alert_id' => $alert->id])
        ->and(AlertFixtures::told(AlertNotices::WAITING))->toBe([$doctor->id, $doctor->id]);
});

it('tells the doctors who are on duty now, not those of the shift that has ended', function (): void {
    [$shift] = AlertFixtures::duty();
    AlertFixtures::danger($this->user, $this->person);
    $this->clock->advance('5 minutes');
    AlertFixtures::endShift($shift);
    $doctor = RosterFixtures::doctor(['DUT'], 'Next Doctor');
    QueueFixtures::seats(RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Next Leader'), [$doctor], '2027-01-15 12:05', '2027-01-15 20:00'), 'available');
    $this->clock->advance('1 minute');
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', '35'));

    expect(AlertFixtures::told(AlertNotices::WAITING))->toHaveCount(2)->and(AlertFixtures::told(AlertNotices::WAITING)[1])->toBe($doctor->user_id);
});

it('never lets a new danger disappear into an alert that is taken, escalated, old, of another kind or of another person', function (Closure $before): void {
    [, $doctor] = AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    [$who, $person, $value] = $before->call($this, $alert, $doctor);
    [$saved] = AlertFixtures::type($who, $person, $value);

    expect($saved->alert?->id)->not->toBeNull()->not->toBe($alert->id)->and(($this->alerts)())->toHaveCount(2)
        ->and($saved->value->refresh()->folded_into_alert_id)->toBeNull();
})->with([
    'taken' => [function (CriticalAlert $alert, User $doctor): array {
        app(AcknowledgeAlert::class)->handle($doctor, $alert->id);

        return [$this->user, $this->person, AlertFixtures::value('glucose', '35')];
    }],
    'escalated' => [function (CriticalAlert $alert): array {
        MessageFixtures::setting('alerts.critical_ack_minutes', 5);
        $this->clock->advance('5 minutes');
        app(EscalateOverdueAlerts::class)->handle();

        return [$this->user, $this->person, AlertFixtures::value('glucose', '35')];
    }],
    'fifteen minutes old' => [function (): array {
        $this->clock->advance('15 minutes');

        return [$this->user, $this->person, AlertFixtures::value('glucose', '35')];
    }],
    'of another kind' => [fn (): array => [$this->user, $this->person, AlertFixtures::value('pulse', '180')]],
    'of another person' => [fn (): array => [...PeopleFixtures::patient('Kamal Hossain'), AlertFixtures::value('glucose', '35')]],
]);

it('makes one alert of ten values inside the window', function (): void {
    AlertFixtures::duty();
    $values = array_map(fn (int $number): NewValue => AlertFixtures::value('glucose', (string) $number), range(30, 39));
    AlertFixtures::type($this->user, $this->person, ...$values);

    expect(($this->alerts)())->toHaveCount(1)->and(Observation::query()->whereNotNull('folded_into_alert_id')->count())->toBe(9);
});

it('raises nothing for some minutes after a false alarm only where the setting says so, and keeps that nobody was told', function (int $minutes, int $later, string $answer): void {
    MessageFixtures::setting('alerts.false_alarm_cooling_minutes', $minutes);
    [, $doctor] = AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    app(AcknowledgeAlert::class)->handle($doctor, $alert->id);
    app(WriteAlertOutcome::class)->handle($doctor, $alert->id, AlertOutcome::FalseAlarm, 'A slip of the finger');
    $this->clock->advance("{$later} minutes");
    [$saved] = AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', '35'));

    expect($saved->value->refresh()->only(['is_critical', 'danger_check']))->toBe(['is_critical' => true, 'danger_check' => $answer])
        ->and($saved->alert === null)->toBe($answer === 'not_sent')->and(($this->alerts)())->toHaveCount($answer === 'not_sent' ? 1 : 2);
})->with(['off, as it starts' => [0, 1, 'checked'], 'inside the time' => [60, 59, 'not_sent'], 'after it' => [60, 60, 'checked']]);

it('goes by the queue of urgent work, and tells nobody of an alert that was taken before it ran', function (): void {
    Queue::fake();
    [, $doctor] = AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    Queue::assertPushedOn('critical', TellCriticalAlertJob::class);
    app(AcknowledgeAlert::class)->handle($doctor, $alert->id);
    app()->call([new TellCriticalAlertJob($alert->id, $alert->observation_id), 'handle']);

    expect(AlertFixtures::told(AlertNotices::WAITING))->toBe([]);
});

it('checks once more when a new danger list was published in between', function (): void {
    AlertFixtures::duty();
    $old = DB::table('rule_sets')->where('kind', 'critical_values')->where('status', 'active')->value('id');
    app(RuleSetService::class)->active(RuleSetKind::CriticalValues);
    // Past the service, so what it remembers is the old list.
    $new = AlertFixtures::publish();
    $alert = AlertFixtures::danger($this->user, $this->person);

    expect($new)->not->toBe($old)->and($alert->rule()->sole()->rule_set_id)->toBe($new)->and(Observation::query()->count())->toBe(1);
});
