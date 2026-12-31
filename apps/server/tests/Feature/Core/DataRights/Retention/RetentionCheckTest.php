<?php

declare(strict_types=1);

use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\DataRights\Retention\RetentionCheck;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\Ids\SystemActor;
use Tests\Support\AccessFixtures;

/* The health line of the nightly deletion (plan-WP-25 decision 19): nobody would see that it stands still. */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot('2027-06-01 20:00:00');
    $this->problem = function (): ?string {
        try {
            app(RetentionCheck::class)->run();
        } catch (RuntimeException $red) {
            return $red->getMessage();
        }

        return null;
    };
});

it('is on the health page, red before the first night, green after it, and red again when a night is missing', function (): void {
    expect(config()->array('health.checks'))->toContain(RetentionCheck::class)->and(app(RetentionCheck::class)->name())->toBe('retention')
        ->and(($this->problem)())->toContain('foundation.devices did not run');

    app(RetentionNight::class)->run();
    $this->clock->advance('25 hours');
    expect(($this->problem)())->toBeNull();
    $this->clock->advance('2 hours');
    expect(($this->problem)())->toContain('foundation.devices did not run');
});

it('is red while a rule is stopped or failed, and green again when an admin has released it', function (): void {
    app(RetentionNight::class)->run();
    $run = RetentionRun::query()->where('rule', 'foundation.devices')->firstOrFail();
    $run->forceFill(['status' => 'failed', 'reason' => 'error'])->save();
    expect(($this->problem)())->toBe('retention: foundation.devices failed');

    $run->forceFill(['status' => 'stopped', 'reason' => 'brake_rows'])->save();
    expect(($this->problem)())->toBe('retention: foundation.devices was stopped');

    $run->forceFill(['released_by' => SystemActor::ID, 'released_at' => $this->clock->now(), 'release_reason' => 'Looked at the list'])->save();
    expect(($this->problem)())->toBeNull();
});

it('is red a year before a rule that is not built yet comes due', function (): void {
    $this->clock->set('2030-12-02 20:00:00');
    app(RetentionNight::class)->run();

    expect(($this->problem)())->toContain('retention.complaints.years comes due and nothing deletes it');
});
