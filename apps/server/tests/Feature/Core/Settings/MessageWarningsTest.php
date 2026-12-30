<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\Notify\Notifier;
use App\Core\Settings\Checks\SmsByNotice;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\WarningText;
use Tests\Support\MessageFixtures;

/*
 * What the dialog says before a new name of ours or another SMS of a notice is saved (plan-WP-15 decisions 5 and 10). It warns and
 * never refuses.
 */

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    $this->settings = app(SettingsService::class)->asSystem();
});

/** @return list<array{string, array<string, string|int>}> */
function messageWarnings(string $key, mixed $value): array
{
    return array_map(fn (WarningText $one): array => [$one->key, $one->values], app(SettingsService::class)->warnings($key, $value, SettingScope::global()));
}

it('says which texts become two SMS with a longer name, and saves it all the same', function (): void {
    $long = 'স্বাস্থ্য বন্ধু বাংলাদেশ';
    [[$key, $values]] = messageWarnings('brand.name_bn', $long);

    expect($key)->toBe('admin_settings.warning.brand_sms_parts')->and($values['count'])->toBeGreaterThan(3)
        ->and($values['list'])->toContain('booking.moved (2)')
        ->and((new WarningText($key, $values))->text())->toContain('booking.moved (2)');

    $this->settings->set('brand.name_bn', $long, SettingScope::global(), 'Test');
    expect($this->settings->fresh('brand.name_bn'))->toBe($long);
});

it('says nothing when no text costs more', function (string $key, mixed $value): void {
    expect(messageWarnings($key, $value))->toBe([]);
})->with([['brand.name_bn', 'দরদী'], ['brand.name_en', 'Doro'], ['brand.name_en', null]]);

it('says how many of the notices were written in the last 7 days, for each switch that changes', function (): void {
    $user = MessageFixtures::login();
    $values = ['doctor' => 'Dr. Rahman', 'date' => '16/01/2027', 'time' => '18:00'];
    app(Notifier::class)->notify($user, 'booking.moved', $values, withSms: false);
    $this->clock->advance('P8D');
    app(Notifier::class)->notify($user, 'booking.moved', $values, withSms: false);
    app(Notifier::class)->notify($user, 'booking.cancelled', $values, withSms: false);
    $today = $this->settings->fresh(SmsByNotice::KEY);
    app()->setLocale('en');

    expect(Notification::query()->count())->toBe(3)
        ->and(messageWarnings(SmsByNotice::KEY, $today))->toBe([])
        ->and(messageWarnings(SmsByNotice::KEY, ['booking_changed' => false] + $today))->toBe([
            ['admin_settings.warning.sms_by_notice', ['name' => 'booking_changed', 'count' => 2]],
            ['admin_settings.warning.sms_booking_changed_off', []],
        ])
        ->and(messageWarnings(SmsByNotice::KEY, ['payment' => true] + $today))->toBe([['admin_settings.warning.sms_by_notice', ['name' => 'payment', 'count' => 0]]])
        ->and((new WarningText('admin_settings.warning.sms_by_notice', ['name' => 'payment', 'count' => 4]))->text())->toContain('4')
        ->and((new WarningText('admin_settings.warning.sms_booking_changed_off'))->text())->not->toContain('opens no task')->toContain('call list');
});
