<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Vault\Support\LiveShareCount;
use Carbon\CarbonImmutable;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/* The line about shares on the vault list (plan-WP-18 decision 41). No PIN was asked, so a share leaves something to see. */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [, $this->person] = PeopleFixtures::patient();
    $this->item = VaultFixtures::item($this->person);
    [, $this->doctorId] = VaultFixtures::doctor();
});

it('says nothing when nothing was ever shared', function (): void {
    $line = LiveShareCount::for($this->person->id);

    expect([$line->doctorsNow, $line->lastSharedAt])->toBe([0, null]);
});

it('counts doctors, not papers, and nobody else\'s shares', function (): void {
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId);
    VaultFixtures::shareWithDoctor(VaultFixtures::item($this->person), $this->doctorId);
    VaultFixtures::shareWithDoctor($this->item, VaultFixtures::doctor()[1]);
    VaultFixtures::shareWithDoctor(VaultFixtures::item(PeopleFixtures::patient('Kamal Hossain')[1]), VaultFixtures::doctor()[1]);

    expect(LiveShareCount::for($this->person->id)->doctorsNow)->toBe(2);
});

it('still names the day after a share was stopped within the minute, for seven days', function (): void {
    $began = CarbonImmutable::now();
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId);
    $this->clock->advance('30 seconds');
    app(DoctorShares::class)->endOfItem($this->person->id, $this->item->id);

    $line = LiveShareCount::for($this->person->id);
    expect($line->doctorsNow)->toBe(0)
        ->and($line->lastSharedAt?->equalTo($began))->toBeTrue();

    $this->clock->set($began->addDays(7)->subSecond());
    expect(LiveShareCount::for($this->person->id)->lastSharedAt)->not->toBeNull();
    $this->clock->set($began->addDays(7));
    expect(LiveShareCount::for($this->person->id)->lastSharedAt)->toBeNull();
});

it('names the newest of several shares', function (): void {
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId, CarbonImmutable::now()->addDays(20));
    $this->clock->advance('2 days');
    $second = CarbonImmutable::now();
    VaultFixtures::shareWithDoctor(VaultFixtures::item($this->person), VaultFixtures::doctor()[1], $second->addHour());
    $this->clock->advance('1 day');

    $line = LiveShareCount::for($this->person->id);
    expect($line->doctorsNow)->toBe(1)
        ->and($line->lastSharedAt?->equalTo($second))->toBeTrue();
});
