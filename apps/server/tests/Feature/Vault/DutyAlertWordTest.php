<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\OpenAlertCount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AlertFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\ShareFixtures;

/*
 * A dangerous value that comes while a doctor sits at the duty desk (walk, finding 48): the question the page asks by itself brings the word
 * and the true number of the menu. Never a name, a number or a kind of value (plan-WP-18 decision 31).
 */

const DAW_DESK = '/console/duty';

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->shift, $this->doctor] = AlertFixtures::duty();
});

/** @return array<string, mixed> what a page that stands open gets when it asks for these parts again */
function daw_ask(User $who, string $only = 'dutyAlerts,menuCounts', string $url = DAW_DESK, string $component = 'console/duty/index'): array
{
    test()->flushHeaders()->withHeaders([...SettingsFixtures::inertia(), 'X-Inertia-Partial-Component' => $component, 'X-Inertia-Partial-Data' => $only, 'X-Dorodi-Poll' => '1']);
    $props = ShareFixtures::console($who, $url)->assertOk()->json('props');
    test()->flushHeaders();

    return $props;
}

it('brings a value that comes while the desk stands open, without a word about it or the person', function (): void {
    $before = daw_ask($this->doctor);
    AlertFixtures::danger($this->user, $this->person, '31.25');
    $this->clock->advance('3 minutes');
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('systolic', '200'));
    $after = daw_ask($this->doctor);

    expect($before)->toHaveKey('dutyAlerts', null)->and($before['menuCounts'])->toBe([])
        ->and($after['dutyAlerts'])->toBe(['waiting' => 2, 'newestAt' => '2027-01-15T06:03:00Z', 'againMinutes' => 15, 'isInCall' => false])
        ->and($after['menuCounts'])->toBe(['critical-alerts' => 2])
        ->and((string) json_encode($after))->not->toContain('Rahima', '31.25', 'glucose', 'systolic', $this->person->id);
});

it('is over when somebody has taken it, also another doctor, and the number of the menu stays true', function (): void {
    $other = AlertFixtures::also($this->shift);
    $alert = AlertFixtures::danger($this->user, $this->person);
    app(AcknowledgeAlert::class)->handle($other, $alert->id);
    $taken = [daw_ask($this->doctor), daw_ask($other)];
    app()->forgetScopedInstances();
    app(WriteAlertOutcome::class)->handle($other, $alert->id, AlertOutcome::ContactedPatient, null);
    $done = daw_ask($this->doctor);

    foreach ($taken as $props) {
        expect($props['dutyAlerts'])->toBeNull()->and($props['menuCounts'])->toBe(['critical-alerts' => 1]);
    }
    expect($done['dutyAlerts'])->toBeNull()->and($done['menuCounts'])->toBe([]);
});

it('says when the doctor talks with a patient, so that the page does not ring into the call', function (): void {
    AlertFixtures::danger($this->user, $this->person);
    // A booked consult of before the shift that runs late.
    $booking = OfficeFixtures::row($this->person->id, $this->user->id, AlertFixtures::doctorId($this->doctor), 'in_call', '2027-01-15 10:00');
    $before = daw_ask($this->doctor)['dutyAlerts'];
    $session = CallSession::factory()->create([
        'consult_id' => Consult::factory()->inProgress()->create(['booking_id' => $booking->id])->id,
        'gate_opened_at' => $this->clock->now(), 'gate_reason' => 'mode_off', 'last_seen_at' => $this->clock->now(),
    ]);
    CallParticipant::factory()->create(['call_session_id' => $session->id, 'user_id' => $this->doctor->id, 'role' => 'doctor', 'connected' => true]);
    $talks = daw_ask($this->doctor)['dutyAlerts'];
    // A call nobody has looked at for a while is no reason to keep still: a lost row must not silence the desk for ever.
    $this->clock->advance('2 minutes');

    expect($before)->toMatchArray(['waiting' => 1, 'isInCall' => false])->and($talks)->toMatchArray(['waiting' => 1, 'isInCall' => true])
        ->and(daw_ask($this->doctor)['dutyAlerts'])->toMatchArray(['waiting' => 1, 'isInCall' => false]);
});

it('tells a supervisor without a shift of the values that are before them: not of one the running shift still has', function (): void {
    AlertFixtures::danger($this->user, $this->person);
    $supervisor = RosterFixtures::login(RosterFixtures::doctor(['SUP'], 'The Supervisor'));
    $during = daw_ask($supervisor);
    AlertFixtures::endShift($this->shift);
    $after = daw_ask($supervisor);

    // The same rule as their list (AlertDesk::openFor).
    expect($during['dutyAlerts'])->toBeNull()->and($during['menuCounts'])->toBe([])
        ->and($after['dutyAlerts'])->toMatchArray(['waiting' => 1])->and($after['menuCounts'])->toBe(['critical-alerts' => 1]);
});

it('tells nobody else: not a doctor whose shift is over, and not a patient', function (): void {
    AlertFixtures::danger($this->user, $this->person);
    AlertFixtures::endShift($this->shift);
    $late = daw_ask($this->doctor);
    PeopleFixtures::web($this->user);
    $patient = PeopleFixtures::visit('/app/account')->assertOk()->viewData('page')['props'];

    expect($late['dutyAlerts'])->toBeNull()->and($late['menuCounts'])->toBe([])->and($patient)->not->toHaveKey('dutyAlerts')->and($patient)->not->toHaveKey('menuCounts');
});

it('rings again after the minutes a doctor has to take it', function (): void {
    MessageFixtures::setting('alerts.critical_ack_minutes', 20);
    AlertFixtures::danger($this->user, $this->person);

    expect(daw_ask($this->doctor)['dutyAlerts']['againMinutes'])->toBe(20);
});

it('stands on a page that is opened, and is not there while nothing waits', function (): void {
    $open = fn (): array => json_decode((string) json_encode(ShareFixtures::console($this->doctor, DAW_DESK)->assertOk()->viewData('page')), true)['props'];
    $quiet = $open();
    AlertFixtures::danger($this->user, $this->person);

    expect($quiet)->not->toHaveKey('dutyAlerts')->and($open()['dutyAlerts'])->toMatchArray(['waiting' => 1]);
});

it('keeps the page when the question about the values fails: the number is left out and the line of patients stands', function (): void {
    Exceptions::fake();
    $this->app->bind(OpenAlertCount::class, fn () => throw new RuntimeException('no alerts today'));
    $props = daw_ask($this->doctor, 'dutyAlerts,waiting');

    expect($props['waiting'])->toBe(0)->and($props['dutyAlerts'])->toBeNull();
});

it('costs one statement about the values for the word and the number together, and none when the page does not ask for them', function (): void {
    foreach (['glucose' => '31', 'systolic' => '200', 'pulse' => '200'] as $code => $number) {
        AlertFixtures::type($this->user, $this->person, AlertFixtures::value($code, $number));
    }
    $count = function (string $only): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        daw_ask($this->doctor, $only);
        $asked = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => ! str_contains($sql, '"setting_definitions"') && ! str_starts_with($sql, 'SET LOCAL'));
        DB::disableQueryLog();

        return [count($asked), count(array_filter($asked, fn (string $sql): bool => str_contains($sql, 'critical_alerts')))];
    };
    [$without, $none] = $count('waiting,offer,patient');
    [$with, $one] = $count('waiting,offer,patient,dutyAlerts,menuCounts');

    // The seat of the doctor (4), the values, and whether a call runs.
    expect([$none, $one])->toBe([0, 1])->and($with - $without)->toBeLessThanOrEqual(8);
});
