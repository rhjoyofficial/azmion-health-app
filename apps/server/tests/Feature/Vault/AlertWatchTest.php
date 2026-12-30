<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Core\Health\HealthCheck;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\EscalateOverdueAlerts;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\DataRights\OpenAlertBlocker;
use App\Modules\Vault\Jobs\TellCriticalAlertJob;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\OverdueAlertsCheck;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\SupervisorOptions;
use Tests\Support\AlertFixtures;
use Tests\Support\PeopleFixtures;

/* plan-WP-18 decisions 35 and 63: what watches over the alerts when something of ours stands still. */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [, $this->doctor] = AlertFixtures::duty();
    $this->look = function (): string {
        try {
            app(OverdueAlertsCheck::class)->run();
        } catch (RuntimeException $red) {
            return $red->getMessage();
        }

        return 'green';
    };
});

it('escalates every minute, in the scheduler itself, with a lock that ends by itself after two minutes', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => str_contains((string) $event->command, 'vault:escalate-alerts')));

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('* * * * *')->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->expiresAt)->toBe(2)->and($events[0]->runInBackground)->toBeFalse()->and($events[0]->evenInMaintenanceMode)->toBeTrue();
});

it('has a worker for the queue its messages go by, on every machine, and it goes on in maintenance mode', function (string $environment): void {
    $queue = (new TellCriticalAlertJob('a', 'b'))->queue;
    // Horizon's own plan: `defaults` stands under every environment.
    $plan = new ProvisioningPlan('test', config('horizon.environments'), config('horizon.defaults'));
    $workers = collect($plan->parsed[$environment])->filter(fn (SupervisorOptions $one): bool => $one->maxProcesses > 0 && in_array($queue, explode(',', (string) $one->queue), true));

    expect($workers)->toHaveCount(1)->and($workers->firstOrFail()->force)->toBeTrue();
})->with(['production', 'local']);

it('runs as a command', function (): void {
    AlertFixtures::danger($this->user, $this->person);
    $this->clock->advance('15 minutes');
    $this->artisan('vault:escalate-alerts')->expectsOutput('Escalated: 1.')->assertSuccessful();

    expect(CriticalAlert::query()->sole()->escalation)->toBe('not_acknowledged');
});

it('turns the health page red when the escalation stands still', function (): void {
    expect(config('health.checks'))->toContain(OverdueAlertsCheck::class)->and(app(OverdueAlertsCheck::class))->toBeInstanceOf(HealthCheck::class);
    $alert = AlertFixtures::danger($this->user, $this->person);
    $this->clock->advance('17 minutes');
    expect(($this->look)())->toBe('green');
    $this->clock->advance('1 second');
    expect(($this->look)())->toContain('waits for a doctor');

    app(AcknowledgeAlert::class)->handle($this->doctor, $alert->id);
    expect(($this->look)())->toBe('green');
    $this->clock->advance('32 minutes');
    expect(($this->look)())->toBe('green');
    $this->clock->advance('1 second');
    expect(($this->look)())->toContain('no outcome');
    app(EscalateOverdueAlerts::class)->handle();
    expect(($this->look)())->toBe('green');
});

it('turns red when an alert is open for a day, escalated or not reached', function (): void {
    $alert = AlertFixtures::danger($this->user, $this->person);
    app(AcknowledgeAlert::class)->handle($this->doctor, $alert->id);
    app(WriteAlertOutcome::class)->handle($this->doctor, $alert->id, AlertOutcome::NotReached, null);
    $this->clock->advance('24 hours');
    expect(($this->look)())->toBe('green');
    $this->clock->advance('1 second');
    expect(($this->look)())->toContain('24 hours');
    app(WriteAlertOutcome::class)->handle($this->doctor, $alert->id, AlertOutcome::ContactedPatient, null);
    expect(($this->look)())->toBe('green');
});

it('lets nobody be deleted while an alert is open', function (): void {
    $blocker = app(OpenAlertBlocker::class);
    $asked = array_map(fn (object $one): string => $one::class, iterator_to_array(app()->tagged(PersonDataRegistry::BLOCKERS), false));
    expect($asked)->toContain(OpenAlertBlocker::class)->and($blocker->blocks($this->person->id))->toBeNull();
    $alert = AlertFixtures::danger($this->user, $this->person);
    [, $other] = PeopleFixtures::patient('Kamal Hossain');
    expect($blocker->blocks($this->person->id))->toBe('open_critical_alert')->and($blocker->blocks($other->id))->toBeNull();

    app(AcknowledgeAlert::class)->handle($this->doctor, $alert->id);
    app(WriteAlertOutcome::class)->handle($this->doctor, $alert->id, AlertOutcome::NotReached, null);
    expect($blocker->blocks($this->person->id))->toBe('open_critical_alert');
    app(WriteAlertOutcome::class)->handle($this->doctor, $alert->id, AlertOutcome::ContactedPatient, null);
    expect($blocker->blocks($this->person->id))->toBeNull();
});
