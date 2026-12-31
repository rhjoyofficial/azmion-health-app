<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\EscalateOverdueAlerts;
use App\Modules\Vault\Actions\Alerts\TakeOverAlert;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertNotices;
use App\Modules\Vault\Support\PersonRow;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AlertFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RacePair;

/*
 * The races of a dangerous value (plan-WP-18 decisions 28, 33 and 35): two connections that commit, both orders, at READ COMMITTED and at
 * REPEATABLE READ. Whoever is first: one doctor has the alert, no danger is lost, and nobody is told twice.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->pair = new RacePair;
    [$this->clock, $this->user, $this->person, $this->shift, $this->one, $this->two] = $this->pair->committed(function (): array {
        $clock = AlertFixtures::boot();
        [$user, $person] = PeopleFixtures::patient();
        [$shift, $one] = AlertFixtures::duty();

        return [$clock, $user, $person, $shift, $one, AlertFixtures::also($shift)];
    });
    $this->typed = function (string $number): string {
        app()->forgetScopedInstances();
        auth()->setUser($this->user);

        return AlertFixtures::danger($this->user, $this->person, $number)->id;
    };
    // A transaction hands its connection to the work, so this one takes nothing.
    $this->danger = fn (): string => ($this->typed)('30');
    $this->take = fn (User $doctor): Closure => function () use ($doctor): string {
        app()->forgetScopedInstances();
        auth()->setUser($doctor);
        app(AuditContext::class)->setActorRole('DUT');

        return app(AcknowledgeAlert::class)->handle($doctor, $this->alert)->assigned_doctor_id ?? '';
    };
    $this->escalate = function (): int {
        app()->forgetScopedInstances();

        return app(EscalateOverdueAlerts::class)->handle();
    };
    $this->now = fn (): CriticalAlert => $this->pair->on(fn (): CriticalAlert => CriticalAlert::query()->findOrFail($this->alert));
});

afterEach(function (): void {
    $this->pair->down();
});

it('gives an alert to one of two doctors who take it at once', function (string $level): void {
    $this->alert = $this->pair->committed($this->danger);
    $answer = $this->pair->raceThenAgain($level, ($this->take)($this->one), ($this->take)($this->two));

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe('already_acknowledged')
        ->and(($this->now)()->assigned_doctor_id)->toBe($this->pair->on(fn (): string => AlertFixtures::doctorId($this->one)));
})->with(RacePair::LEVELS);

it('escalates or is taken in time when both come at the same second, and tells the patient at most once', function (string $level, bool $isEscalationFirst): void {
    $this->alert = $this->pair->committed($this->danger);
    $this->clock->advance('15 minutes');
    $take = ($this->take)($this->one);
    $answer = $isEscalationFirst ? $this->pair->raceThenAgain($level, $this->escalate, $take) : $this->pair->raceThenAgain($level, $take, $this->escalate);
    $alert = ($this->now)();

    expect($answer)->toMatchArray(['waited' => true, 'error' => null])
        ->and($alert->acknowledged_at)->not->toBeNull()
        ->and($alert->escalated_at !== null)->toBe($isEscalationFirst)
        ->and($this->pair->on(fn (): int => count(AlertFixtures::told(AlertNotices::ESCALATED))))->toBe($isEscalationFirst ? 1 : 0);
})->with(RacePair::LEVELS)->with(['the escalation is first' => true, 'the doctor is first' => false]);

it('lets one of two doctors take it over', function (string $level): void {
    $this->alert = $this->pair->committed($this->danger);
    $this->pair->committed(($this->take)($this->one));
    $third = $this->pair->committed(fn (): User => AlertFixtures::also($this->shift, 'Third Doctor'));
    $this->clock->advance('2 hours');
    $this->pair->committed($this->escalate);
    $from = $this->pair->on(fn (): string => AlertFixtures::doctorId($this->one));
    $over = fn (User $doctor): Closure => function () use ($doctor, $from): string {
        app()->forgetScopedInstances();
        auth()->setUser($doctor);

        return app(TakeOverAlert::class)->handle($doctor, $this->alert, $from)->id;
    };
    $answer = $this->pair->raceThenAgain($level, $over($this->two), $over($third));

    expect($answer)->toMatchArray(['waited' => true, 'error' => 'already_taken_over'])
        ->and(($this->now)()->assigned_doctor_id)->toBe($this->pair->on(fn (): string => AlertFixtures::doctorId($this->two)));
})->with(RacePair::LEVELS);

it('makes one alert of two values of one kind that are typed at once', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->typed)('30'), fn () => ($this->typed)('31'));

    expect($answer)->toMatchArray(['waited' => true, 'error' => null])
        ->and($this->pair->on(fn (): array => [CriticalAlert::query()->count(), Observation::query()->whereNotNull('folded_into_alert_id')->count()]))->toBe([1, 1]);
})->with(RacePair::LEVELS);

it('never lets a new danger join an alert that a doctor takes at the same moment', function (string $level, bool $isDoctorFirst): void {
    $this->alert = $this->pair->committed($this->danger);
    $take = ($this->take)($this->one);
    $type = fn () => ($this->typed)('33');
    $answer = $isDoctorFirst ? $this->pair->raceThenAgain($level, $take, $type) : $this->pair->raceThenAgain($level, $type, $take);
    [$alerts, $folded] = $this->pair->on(fn (): array => [CriticalAlert::query()->count(), Observation::query()->whereNotNull('folded_into_alert_id')->count()]);

    // The value was there before the doctor pressed, or it has an alert of its own.
    expect($answer)->toMatchArray(['waited' => true, 'error' => null])
        ->and([$alerts, $folded])->toBe($isDoctorFirst ? [2, 0] : [1, 1]);
})->with(RacePair::LEVELS)->with(['the doctor is first' => true, 'the value is first' => false]);

it('saves no value and raises no alert for a person who is switched off at the same moment', function (string $level, bool $isValueFirst): void {
    $off = function (): string {
        app()->forgetScopedInstances();
        app(PersonRow::class)->lock($this->person->id);
        DeletionFixtures::off($this->person, $this->user);

        return 'off';
    };
    $answer = $isValueFirst ? $this->pair->raceThenAgain($level, $this->danger, $off) : $this->pair->raceThenAgain($level, $off, $this->danger);

    expect($answer['waited'])->toBeTrue()
        ->and((string) $answer['error'])->{$isValueFirst ? 'toBe' : 'toStartWith'}($isValueFirst ? '' : NotFoundHttpException::class)
        ->and($this->pair->on(fn (): array => [Observation::query()->count(), CriticalAlert::query()->count()]))->toBe($isValueFirst ? [1, 1] : [0, 0]);
})->with(RacePair::LEVELS)->with(['the value is first' => true, 'the switching off is first' => false]);
