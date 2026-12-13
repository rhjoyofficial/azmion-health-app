<?php

declare(strict_types=1);

use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleModeRefusal;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Tests\Support\FactorsFixtures;

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    $this->actingAs(User::factory()->create());
    // WP-07 group B: set() now checks the edit permission and the step-up itself; these tests are about other things.
    FactorsFixtures::allowSettings();
    $this->sample = app(SampleMode::class);
});

function sampleModeOff(): SampleMode
{
    app(SettingsService::class)->set('system.sample_mode', false, SettingScope::global(), 'Going live in the test');
    app()->forgetScopedInstances();

    return app(SampleMode::class);
}

it('is on by default (spec/08 system.sample_mode = true)', function (): void {
    expect($this->sample->isOn())->toBeTrue()
        ->and($this->sample->commandRefusal())->toBeNull();

    $this->sample->assertOn('Single-person rule publish');
});

it('refuses sample-only actions once sample mode is off', function (): void {
    $sample = sampleModeOff();

    expect($sample->isOn())->toBeFalse()
        ->and(fn () => $sample->assertOn('Single-person rule publish'))
        ->toThrow(SampleModeRefusal::class, 'Single-person rule publish is allowed only while the setting system.sample_mode is on.');

    $refusal = null;
    try {
        $sample->assertOn('OTP log');
    } catch (SampleModeRefusal $caught) {
        $refusal = $caught;
    }
    expect($refusal?->reason)->toBe('sample_mode_off');
});

it('knows a sample BMDC number by its prefix', function (): void {
    expect(SampleMode::isSampleBmdc('SAMPLE-1234'))->toBeTrue()
        ->and(SampleMode::isSampleBmdc('A-12345'))->toBeFalse()
        ->and(SampleMode::isSampleBmdc('sample-1234'))->toBeFalse();
});

it('blocks a real-looking BMDC number for a sample doctor and while sample mode is on', function (): void {
    $this->sample->assertBmdcAllowed('SAMPLE-0001', isSample: true);
    $this->sample->assertBmdcAllowed('SAMPLE-0002', isSample: false);

    expect(fn () => $this->sample->assertBmdcAllowed('A-12345', isSample: true))->toThrow(SampleModeRefusal::class)
        ->and(fn () => $this->sample->assertBmdcAllowed('A-12345', isSample: false))->toThrow(SampleModeRefusal::class);
});

it('allows a real BMDC number for a real doctor once sample mode is off, never for a sample doctor', function (): void {
    $sample = sampleModeOff();

    $sample->assertBmdcAllowed('A-12345', isSample: false);

    expect(fn () => $sample->assertBmdcAllowed('A-12345', isSample: true))->toThrow(SampleModeRefusal::class);
});
