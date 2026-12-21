<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * plan-WP-08 decision 46 (review R10): step-up and the PIN-reset cool-off. Step 1 builds the guard every Action on
 * the list calls, SensitiveAction::check(); the data-driven pass over the routes of decision 46 (web and API, each
 * action refused without a fresh step-up, refused in the cool-off, passing with both, and the narrowing twins passing
 * with neither) is added here by the lead in step 4, once the routes exist.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function sulFresh(bool $fresh): void
{
    app()->instance(StepUpGate::class, new class($fresh) implements StepUpGate
    {
        public function __construct(private readonly bool $fresh) {}

        public function isFresh(): bool
        {
            return $this->fresh;
        }
    });
}

/** @return array{0: string, 1: int, 2: ?int}|null the problem SensitiveAction::check() threw, or null when it passed */
function sulCheck(User $user): ?array
{
    try {
        app(SensitiveAction::class)->check($user);

        return null;
    } catch (AuthProblem $problem) {
        return [$problem->problem, $problem->status, $problem->minutes];
    }
}

it('refuses with 403 step_up_required when the step-up is not fresh', function (): void {
    sulFresh(false);

    expect(sulCheck(FactorsFixtures::user(['PAT'])))->toBe(['step_up_required', 403, null]);
});

it('refuses with 409 cooloff_active and the minutes left during the cool-off after a PIN reset, even with a fresh step-up', function (): void {
    sulFresh(true);
    $user = FactorsFixtures::user(['PAT']);
    // security.pin_reset_cooloff_hours is 24 by default: reset 23 hours and 30 minutes ago leaves 30 minutes.
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHours(23)->subMinutes(30)])->save();

    expect(sulCheck($user->refresh()))->toBe(['cooloff_active', 409, 30]);
});

it('asks for the step-up first when both are missing (the middleware answers the same)', function (): void {
    sulFresh(false);
    $user = FactorsFixtures::user(['PAT']);
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();

    expect(sulCheck($user->refresh())[0])->toBe('step_up_required');
});

it('passes with a fresh step-up and no cool-off, and again once the cool-off has ended', function (): void {
    sulFresh(true);
    $user = FactorsFixtures::user(['PAT']);

    expect(sulCheck($user))->toBeNull();

    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHours(25)])->save();

    expect(sulCheck($user->refresh()))->toBeNull();
});
