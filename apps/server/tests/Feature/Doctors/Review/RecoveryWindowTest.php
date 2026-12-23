<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Actions\ResetSecondStep;
use Tests\Support\AccessFixtures;
use Tests\Support\RecoveryFixtures as Recovery;
use Tests\Support\ReviewFixtures;

/*
 * The two-admin window is never shorter than the time an account stays open for a new PIN after a reset (plan-WP-11
 * decision 50): with a shorter setting one admin could reset, wait, change the number and set the PIN on the new one.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->one = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->two = AccessFixtures::staff(['ADM'], 'Admin Two');
    $this->doctor = Recovery::doctor();
    ReviewFixtures::setting('doctors.account_recovery.second_admin_hours', 1);
});

function wp11r3_step(string $step, User $by, Doctor $doctor): bool
{
    return $step === RecoveryStep::Phone->value ? Recovery::change($by, $doctor) : Recovery::reset($by, $doctor);
}

dataset('both orders', [
    'the number, then the PIN' => ['phone_changed', 'second_step_reset'],
    'the PIN, then the number' => ['second_step_reset', 'phone_changed'],
]);

it('refuses the same admin after two hours although the setting says one', function (string $first, string $second): void {
    wp11r3_step($first, $this->one, $this->doctor);
    $this->clock->advance('+2 hours');

    expect(ReviewFixtures::refusal(fn () => wp11r3_step($second, $this->one, $this->doctor)))->toBe(['second_admin_required', 409]);
})->with('both orders');

it('counts another admin after two hours as the pair', function (string $first, string $second): void {
    wp11r3_step($first, $this->one, $this->doctor);
    $this->clock->advance('+2 hours');

    expect(wp11r3_step($second, $this->two, $this->doctor))->toBeTrue()
        ->and(AccessFixtures::notices($this->one, 'security.doctor_recovery_paired'))->toBe(1);
})->with('both orders');

it('lets the same admin again one second after the account closed for a new PIN', function (string $first, string $second): void {
    wp11r3_step($first, $this->one, $this->doctor);
    $this->clock->advance('+'.ResetSecondStep::ENROL_WINDOW_HOURS.' hours')->advance('-1 second');
    expect(ReviewFixtures::refusal(fn () => wp11r3_step($second, $this->one, $this->doctor)))->toBe(['second_admin_required', 409]);

    $this->clock->advance('+2 seconds');
    expect(wp11r3_step($second, $this->one, $this->doctor))->toBeFalse();
})->with('both orders');
