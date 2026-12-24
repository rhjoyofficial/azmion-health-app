<?php

declare(strict_types=1);

use App\Modules\Foundation\Actions\ResetSecondStep;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\RecoveryFixtures as Recovery;

/*
 * The doctor hears of a reset of the own PIN and second step (plan-WP-11 decisions 4 and 50), not the admins alone. The
 * reset signs every device out, so the message goes by SMS too: a notice in the app alone would reach nobody.
 */

const WP11_OWN_RESET = 'security.own_second_step_reset';

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->other = AccessFixtures::staff(['ADM'], 'Admin Two');
    $this->doctor = Recovery::doctor();
});

it('tells the doctor by SMS and in the app, once, in the own language, and leaves the reason and the admin out', function (string $locale, string $word): void {
    $this->doctor->user->forceFill(['locale' => $locale])->save();
    Recovery::reset($this->admin, $this->doctor);

    $texts = AccessFixtures::texts(Recovery::OLD);
    expect($texts)->toHaveCount(1)
        ->and($texts[0])->toContain($word, (string) ResetSecondStep::ENROL_WINDOW_HOURS)
        ->and($texts[0])->not->toContain('{{')
        ->and($texts[0])->not->toContain('called back')
        ->and($texts[0])->not->toContain('Admin One')
        ->and(AccessFixtures::notices($this->doctor->user, WP11_OWN_RESET))->toBe(1)
        // The admins keep their own notice, and get neither this one nor its text.
        ->and(AccessFixtures::notices($this->admin, WP11_OWN_RESET))->toBe(0)
        ->and(AccessFixtures::notices($this->other, 'security.second_step_reset'))->toBe(1)
        ->and(AccessFixtures::notices($this->doctor->user, 'security.second_step_reset'))->toBe(0);
})->with([['en', 'did not ask'], ['bn', 'দরদী']]);

it('tells nothing when the reset is taken back', function (): void {
    try {
        DB::transaction(function (): void {
            Recovery::reset($this->admin, $this->doctor);
            throw new RuntimeException('taken back');
        });
    } catch (RuntimeException) {
        // As meant.
    }

    expect(AccessFixtures::texts(Recovery::OLD))->toBe([])
        ->and(AccessFixtures::notices($this->doctor->user, WP11_OWN_RESET))->toBe(0);
});
