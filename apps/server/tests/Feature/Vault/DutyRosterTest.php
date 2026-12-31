<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Vault\Support\DutyRoster;
use Illuminate\Support\Facades\DB;
use Tests\Support\AlertFixtures;
use Tests\Support\DutyFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;

/* plan-WP-18 decision 30: the shift that answers a dangerous value, and who is on it. */

beforeEach(function (): void {
    $this->clock = QueueFixtures::boot();
    $this->roster = app(DutyRoster::class);
});

it('names no shift when none runs, or when nobody is there', function (): void {
    expect($this->roster->shiftNow())->toBeNull()->and($this->roster->doctorsNow())->toBe([]);

    [$shift] = AlertFixtures::duty();
    QueueFixtures::seats($shift, 'off');
    expect($this->roster->shiftNow())->toBeNull()->and($this->roster->doctorsNow())->toBe([]);
    QueueFixtures::seats($shift, 'away');
    expect($this->roster->shiftNow())->toBeNull();
});

it('names the shift with a doctor who is free or in a call', function (string $state): void {
    [$shift, $doctor] = AlertFixtures::duty();
    QueueFixtures::seats($shift, $state);

    expect($this->roster->shiftNow())->toBe($shift->id)
        ->and(array_map(fn (User $one): string => $one->id, $this->roster->doctorsNow()))->toBe([$doctor->id]);
})->with(['available', 'busy']);

it('takes the shift that started last of two that run', function (): void {
    [$first] = AlertFixtures::duty();
    $doctor = RosterFixtures::doctor(['DUT'], 'Late Doctor');
    $second = RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Late Leader'), [$doctor], '2027-01-15 11:30', '2027-01-15 18:00');
    QueueFixtures::seats($second, 'available');
    expect($this->roster->shiftNow())->toBe($second->id);

    QueueFixtures::seats($second, 'off');
    expect($this->roster->shiftNow())->toBe($first->id);
});

it('gives a seat to a doctor who is there or away for a moment, and to the supervisor, and to nobody else', function (): void {
    [$shift, $doctor] = AlertFixtures::duty();
    $leader = DutyFixtures::leader($shift);
    foreach (['available', 'busy', 'away'] as $state) {
        QueueFixtures::seats($shift, $state);
        expect($this->roster->seatOf($doctor)?->shiftId)->toBe($shift->id);
    }
    QueueFixtures::seats($shift, 'off');

    expect($this->roster->seatOf($doctor))->toBeNull()
        ->and($this->roster->seatOf($leader)?->isSupervisor)->toBeTrue()
        ->and($this->roster->seatOf(RosterFixtures::login(RosterFixtures::doctor())))->toBeNull();
    DB::table('doctors')->where('user_id', $leader->id)->update(['status' => 'suspended', 'is_bookable' => false]);
    expect($this->roster->seatOf($leader))->toBeNull();
});
