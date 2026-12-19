<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 decision 5a and the Risks line "a cancelled value against a cross check" (security review of 3ee2d87,
 * MEDIUM). A cancel brings back what the level held before the cancelled change. That earlier value was checked when
 * it was saved, but a later save of the other key of a pair only meets the values IN FORCE at its own moment: a value
 * that a scheduled change was going to replace by then is not among them. So a cancel could bring back a pair that
 * spec/08 section 4 refuses. The cancel now runs the cross checks with the value the target's level serves from the
 * target's moment once the change is cancelled (the restored value, or the parent's when the level holds nothing),
 * and is refused with the check's words when one fails; nothing is written then.
 *
 * Check 3 (ConsultWindowCoversFollowUp): access.consult_window_days must be at least followup.report_window_days.
 */

const CANCEL_CHECK_ACCESS = 'access.consult_window_days';
const CANCEL_CHECK_FOLLOWUP = 'followup.report_window_days';

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot('2027-01-15 06:00:00');
    $this->doctor = SettingsFixtures::targets()['doctor'];
    $this->settings = app(SettingsService::class);
});

/** Saves as the editor would and gives the id of the change it wrote. */
function cancelCheckSave(string $key, int $value, SettingScope $scope, ?string $from = null): string
{
    app(SettingsService::class)->set($key, $value, $scope, 'test', $from === null ? null : CarbonImmutable::parse($from));
    [$type, $id] = $scope->target();

    return (string) SettingChange::query()->where('key', $key)->where('scope_type', $type->value)->where('scope_id', $id)
        ->orderByDesc('version')->value('id');
}

it('refuses a cancel that would bring back a value a later save of the pair never met', function (): void {
    cancelCheckSave(CANCEL_CHECK_FOLLOWUP, 7, SettingScope::global());
    cancelCheckSave(CANCEL_CHECK_ACCESS, 14, SettingScope::global());
    $raise = cancelCheckSave(CANCEL_CHECK_ACCESS, 30, SettingScope::global(), '2027-02-01 00:00:00');
    // Checked against the access window in force on 1 March: 30 (the 14 is gone by then), so it passes.
    $followUp = cancelCheckSave(CANCEL_CHECK_FOLLOWUP, 20, SettingScope::global(), '2027-03-01 00:00:00');

    expect(fn () => $this->settings->cancel($raise, 'Keep 14 days'))
        ->toThrow(InvalidSettingValue::class, 'record access window (14 days) shorter than the free follow-up window (20 days)');
    expect(SettingChange::query()->where('action', 'cancel')->count())->toBe(0)
        ->and($this->settings->fresh(CANCEL_CHECK_ACCESS, SettingScope::global(), CarbonImmutable::parse('2027-02-02 00:00:00')))->toBe(30);

    // With the follow-up change cancelled first, nothing breaks and the cancel goes through.
    $this->settings->cancel($followUp, 'Not in March');
    $this->settings->cancel($raise, 'Keep 14 days');

    expect($this->settings->fresh(CANCEL_CHECK_ACCESS, SettingScope::global(), CarbonImmutable::parse('2027-03-02 00:00:00')))->toBe(14)
        ->and(SettingChange::query()->where('action', 'cancel')->count())->toBe(2);
});

it('refuses the cancel of a scheduled clear that would bring back an override a later save never met', function (): void {
    $doctor = SettingScope::doctor($this->doctor);
    cancelCheckSave(CANCEL_CHECK_FOLLOWUP, 7, SettingScope::global());
    cancelCheckSave(CANCEL_CHECK_ACCESS, 25, SettingScope::global());
    cancelCheckSave(CANCEL_CHECK_FOLLOWUP, 20, $doctor);
    $this->settings->clear(CANCEL_CHECK_FOLLOWUP, $doctor, 'Back to the global window', CarbonImmutable::parse('2027-02-01 00:00:00'));
    $clear = (string) SettingChange::query()->where('action', 'clear')->value('id');
    // Checked against the follow-up windows in force on 1 March: global 7, the doctor's level cleared by then.
    cancelCheckSave(CANCEL_CHECK_ACCESS, 10, SettingScope::global(), '2027-03-01 00:00:00');

    expect(fn () => $this->settings->cancel($clear, 'Keep the doctor window'))
        ->toThrow(InvalidSettingValue::class, 'record access window (10 days) shorter than the free follow-up window (20 days)');
    expect(SettingChange::query()->where('action', 'cancel')->count())->toBe(0);
});

it('checks a cancel that leaves the level holding nothing against the parent value, and lets a valid one through', function (): void {
    $doctor = SettingScope::doctor($this->doctor);
    cancelCheckSave(CANCEL_CHECK_FOLLOWUP, 7, SettingScope::global());
    cancelCheckSave(CANCEL_CHECK_ACCESS, 14, SettingScope::global());
    $override = cancelCheckSave(CANCEL_CHECK_FOLLOWUP, 10, $doctor, '2027-02-01 00:00:00');

    $this->settings->cancel($override, 'No doctor window');

    expect($this->settings->fresh(CANCEL_CHECK_FOLLOWUP, $doctor, CarbonImmutable::parse('2027-02-02 00:00:00')))->toBe(7)
        ->and(SettingChange::query()->where('action', 'cancel')->count())->toBe(1);
});
