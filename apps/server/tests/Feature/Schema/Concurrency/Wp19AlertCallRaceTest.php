<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Vault\Actions\Alerts\CallAfterAlert;
use App\Modules\Vault\Actions\Alerts\TakeOverAlert;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AlertFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FakeCallServer;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RacePair;
use Tests\Support\RosterFixtures;

/*
 * The races of the call after a dangerous value (plan-WP-19 decision 21): two connections that commit, at both levels. Whatever wins: one
 * live consult for one alert, and none beside a finished alert.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->pair = new RacePair;
    [$this->alert, $this->doctor, $this->second] = $this->pair->committed(function (): array {
        QueueFixtures::boot();
        FakeCallServer::bind();
        FakeSmsGateway::bind();
        MessageFixtures::setting('calls.enabled', true);
        [, $person] = BookingFixtures::patient();
        $doctor = RosterFixtures::doctor(['DUT'], 'Duty Doctor');
        $shift = QueueFixtures::shift($doctor);
        $second = AlertFixtures::also($shift);
        $alert = CriticalAlert::factory()->create(['duty_shift_id' => $shift->id, 'observation_id' => Observation::factory()->create(['person_id' => $person->id])->id,
            'acknowledged_at' => now(), 'acknowledged_by' => $doctor->id, 'assigned_doctor_id' => $doctor->id, 'escalated_at' => now(), 'escalation' => 'no_outcome']);

        return [$alert, RosterFixtures::login($doctor), $second];
    });
    $this->call = fn (User $doctor): Closure => function () use ($doctor): string {
        app()->forgetScopedInstances();

        return app(CallAfterAlert::class)->handle($doctor, $this->alert->id);
    };
    $this->write = function (): string {
        app()->forgetScopedInstances();

        return (string) app(WriteAlertOutcome::class)->handle($this->doctor, $this->alert->id, AlertOutcome::ContactedPatient, null)->outcome;
    };
    $this->live = fn (): int => $this->pair->on(fn (): int => Booking::query()->where('critical_alert_id', $this->alert->id)->where('status', 'confirmed')->count());
});

afterEach(fn () => $this->pair->down());

it('makes one consult of two presses', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, ($this->call)($this->doctor), ($this->call)($this->doctor));

    expect($answer['error'])->toBeNull()->and($answer['waited'])->toBeTrue()->and(($this->live)())->toBe(1)
        ->and($this->pair->on(fn (): int => DB::table('consults')->where('id', $answer['value'])->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('leaves no consult beside an alert that is finished in the same moment', function (string $level, bool $callFirst): void {
    $call = ($this->call)($this->doctor);
    $answer = $this->pair->raceThenAgain($level, $callFirst ? $call : $this->write, $callFirst ? $this->write : $call);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe($callFirst ? null : 'alert_finished')->and(($this->live)())->toBe(0);
})->with(RacePair::LEVELS)->with(['the call first' => true, 'the outcome first' => false]);

it('leaves one consult when another doctor takes the alert over in the moment of the call', function (string $level): void {
    $over = function (): string {
        app()->forgetScopedInstances();
        app(TakeOverAlert::class)->handle($this->second, $this->alert->id, AlertFixtures::doctorId($this->doctor));
        app()->forgetScopedInstances();

        return app(CallAfterAlert::class)->handle($this->second, $this->alert->id);
    };
    $answer = $this->pair->raceThenAgain($level, ($this->call)($this->doctor), $over);

    expect($answer['error'])->toBeNull()->and(($this->live)())->toBe(1)
        ->and($this->pair->on(fn (): ?string => Booking::query()->where('status', 'confirmed')->where('critical_alert_id', $this->alert->id)->sole()->doctor_id))
        ->toBe($this->pair->on(fn (): string => AlertFixtures::doctorId($this->second)));
})->with(RacePair::LEVELS);
