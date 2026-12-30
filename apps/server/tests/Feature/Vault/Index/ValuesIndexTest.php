<?php

declare(strict_types=1);

use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\DeskSeat;
use App\Modules\Vault\Support\VaultAccess;
use Illuminate\Database\Eloquent\Builder;
use Tests\Support\AlertFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\PeopleFixtures;

/*
 * The questions about measured values and alerts that are asked again and again (plan-WP-18 decisions 29, 32 and 35): each is read from the
 * index that was made for it. The alerts grow for ever, the open ones do not.
 */

beforeEach(function (): void {
    AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    AlertFixtures::danger($this->user, $this->person);
    $this->plan = fn (Builder $query): string => IndexPlan::of($query->limit(21)->toSql(), $query->getBindings());
});

it('reads one kind of value through time in the order of its index', function (): void {
    $query = app(VaultAccess::class)->values($this->user, $this->person->id)->where('observations.code', 'glucose')->orderByDesc('observed_at')->orderByDesc('observations.id');

    expect($plan = ($this->plan)($query))->toContain('observations_person_code_index')
        ->and($plan)->toContain('Presorted Key: observations.observed_at')
        ->and($plan)->not->toMatch('/(^|->)\s*Sort\s+\(/m');
});

it('reads the open alerts from the index that holds only them', function (): void {
    $seat = new DeskSeat(AlertFixtures::doctorId($this->doctor), $this->shift->id, false);

    expect(($this->plan)(app(AlertDesk::class)->openFor($seat)->orderBy('raised_at')->orderBy('critical_alerts.id')))->toContain('critical_alerts_open_index');
});

it('reads the finished alerts of a shift from the index of the shift', function (): void {
    $seat = new DeskSeat(AlertFixtures::doctorId($this->doctor), $this->shift->id, false);

    expect(($this->plan)(app(AlertDesk::class)->closedFor($seat)->orderByDesc('raised_at')->orderByDesc('critical_alerts.id')))->toContain('critical_alerts_shift_index');
});

it('finds what nobody took in time without reading the alerts that are done', function (): void {
    $due = CriticalAlert::query()->whereNull('critical_alerts.escalated_at')->whereNull('critical_alerts.acknowledged_at')->where('critical_alerts.raised_at', '<=', now())->orderBy('critical_alerts.raised_at');

    expect(($this->plan)($due))->toMatch('/critical_alerts_(escalation|open|unacknowledged)_index/');
});

it('finds the values that were taken back without reading the others', function (): void {
    expect(IndexPlan::of('SELECT id FROM observations WHERE deleted_at IS NOT NULL ORDER BY deleted_at LIMIT 500'))->toContain('observations_purge_index');
});
