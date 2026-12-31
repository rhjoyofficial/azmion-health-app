<?php

declare(strict_types=1);

use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NoticeRules;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\SmsByNotice;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Str;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * `notifications.sms_by_notice` (plan-WP-15 decision 10, Question 1): which notices also go as SMS. The default is the table of the
 * plan, and what protects a person has no name in it, so nobody can switch it off.
 */

/** Every key with an SMS of its own, and whether it goes today: the column "SMS" of the table. */
const SMS_TODAY = [
    'booking.confirmed' => true,
    'booking.moved' => true, 'booking.cancelled' => true, 'booking.doctor_cannot_come' => true,
    'booking.news' => true, 'booking.out_cancelled' => true, 'booking.out_moved' => true, 'booking.out_passed' => true, 'booking.out_offer' => true,
    'booking.reminder_day' => false, 'booking.reminder_hour' => true, 'booking.reminder_soon' => false,
    'booking.doctor_new' => true, 'booking.doctor_moved' => true, 'booking.doctor_cancelled' => true, 'booking.doctor_moved_by_us' => true,
    'complaint.answered' => true,
    // plan-WP-17 decision 24.
    'consult.closed_for_doctor' => true,
    'payment.news' => false,
    'money.paid' => false, 'money.checking' => false, 'money.refund_on_its_way' => false, 'money.refund_arrived' => false,
    'money.refund_in_wallet' => false, 'money.refund_delayed' => false, 'money.request_answered' => false,
    'money.wrong_sum' => false,
    'support.news' => false, 'support.answered' => false,
    // plan-WP-22 decision 14.
    'order.ended' => true, 'order.waiting' => true,
    // Decision 24: the price of a pharmacy stands for some hours only.
    'order.priced' => true,
];

const SMS_ALL_OFF = [
    'booking_confirmed' => false, 'booking_changed' => false, 'reminder_minutes' => [], 'payment' => false,
    'complaint_answer' => false, 'support' => false, 'doctor_booking' => false, 'consult_without_prescription' => false,
    'order_ended' => false, 'partner_waiting' => false, 'order_priced' => false,
];

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    $this->user = MessageFixtures::login();
});

function byNoticeIsOn(string $key): bool
{
    app()->forgetScopedInstances();

    return app(SmsByNotice::class)->isOn(NoticeRules::of($key) ?? throw new RuntimeException("no rule for {$key}"));
}

it('goes by the table of the plan until an admin changes it', function (): void {
    foreach (SMS_TODAY as $key => $isOn) {
        expect(byNoticeIsOn($key))->toBe($isOn, $key);
    }
});

it('counts for the dialog every key that hangs on a switch, and no other', function (): void {
    $bySwitch = [];
    foreach (array_keys(SMS_TODAY) as $key) {
        $bySwitch[(string) NoticeRules::of($key)?->switch][] = $key;
    }

    foreach ($bySwitch as $switch => $keys) {
        expect(NoticeRules::keysOf($switch))->toEqualCanonicalizing($keys);
    }
    expect(NoticeRules::keysOf('nobody_knows'))->toBe([]);
});

it('switches each notice for itself', function (string $name, mixed $off, mixed $on, array $keys): void {
    MessageFixtures::setting(SmsByNotice::KEY, [$name => $on] + SMS_ALL_OFF);
    foreach (array_keys(SMS_TODAY) as $key) {
        expect(byNoticeIsOn($key))->toBe(in_array($key, $keys, true), $key);
    }

    MessageFixtures::setting(SmsByNotice::KEY, SMS_ALL_OFF);
    foreach ($keys as $key) {
        expect(byNoticeIsOn($key))->toBeFalse($key);
    }
})->with([
    ['booking_confirmed', false, true, ['booking.confirmed']],
    ['booking_changed', false, true, [
        'booking.moved', 'booking.cancelled', 'booking.doctor_cannot_come',
        'booking.news', 'booking.out_cancelled', 'booking.out_moved', 'booking.out_passed', 'booking.out_offer',
    ]],
    ['reminder_minutes', [], [1440], ['booking.reminder_day']],
    ['reminder_minutes', [], [60, 10], ['booking.reminder_hour', 'booking.reminder_soon']],
    ['doctor_booking', false, true, ['booking.doctor_new', 'booking.doctor_moved', 'booking.doctor_cancelled', 'booking.doctor_moved_by_us']],
    ['complaint_answer', false, true, ['complaint.answered']],
    ['consult_without_prescription', false, true, ['consult.closed_for_doctor']],
    ['order_ended', false, true, ['order.ended']],
    ['partner_waiting', false, true, ['order.waiting']],
    ['order_priced', false, true, ['order.priced']],
    ['payment', false, true, [
        'payment.news', 'money.paid', 'money.checking', 'money.refund_on_its_way', 'money.refund_arrived', 'money.refund_in_wallet', 'money.refund_delayed',
        'money.request_answered', 'money.wrong_sum',
    ]],
    ['support', false, true, ['support.news', 'support.answered']],
]);

it('counts a name that is missing in a saved value as its default', function (): void {
    app(SettingsService::class)->asSystem()->set(SmsByNotice::KEY, ['booking_confirmed' => false], SettingScope::global(), 'Test');

    expect(byNoticeIsOn('booking.confirmed'))->toBeFalse()
        ->and(byNoticeIsOn('booking.moved'))->toBeTrue()->and(byNoticeIsOn('payment.news'))->toBeFalse()
        ->and(byNoticeIsOn('booking.reminder_hour'))->toBeTrue()->and(byNoticeIsOn('booking.reminder_day'))->toBeFalse();
});

it('refuses a name it does not know, and so everything that can never be switched off', function (array $value): void {
    expect(fn () => app(SettingsService::class)->asSystem()->set(SmsByNotice::KEY, $value, SettingScope::global(), 'Test'))->toThrow(InvalidSettingValue::class);
})->with([
    'the account' => [['security' => false]],
    'the account, by its key' => [['security.pin_locked' => false]],
    'a deletion' => [['accounts.deletion_accepted' => false]],
    'a dangerous value' => [['critical_value' => false]],
    'the ring' => [['call_ringing' => false]],
    'a mark that is no reminder' => [['reminder_minutes' => [30]]],
    'a word where yes or no belongs' => [['payment' => 'yes']],
]);

it('leaves one row without a text where something that must arrive is off, so that somebody calls instead', function (): void {
    MessageFixtures::setting(SmsByNotice::KEY, SMS_ALL_OFF);

    app(Notifier::class)->notify($this->user, 'booking.cancelled', ['doctor' => 'Dr. Rahman', 'date' => '16/01/2027', 'time' => '18:00'],
        personId: (string) Str::uuid7(), about: new MessageAbout('booking', (string) Str::uuid7()));

    $row = MessageLog::query()->sole();
    expect([$row->status, $row->reason, $row->body_enc, $row->due_at, $row->must_arrive])->toBe(['skipped', SmsByNotice::OFF, null, null, true])
        ->and(MessageLog::query()->needsFollowUp()->count())->toBe(1)->and($this->sms->handed)->toBe([])
        ->and(Notification::query()->sole()->channels)->not->toContain(NotifyChannel::Sms);
});

it('writes no SMS for what is off, and always for what protects the account', function (): void {
    MessageFixtures::setting(SmsByNotice::KEY, SMS_ALL_OFF);

    app(Notifier::class)->notify($this->user, 'booking.confirmed', ['doctor' => 'Dr. Rahman', 'date' => '16/01/2027', 'time' => '18:00'],
        personId: (string) Str::uuid7(), about: new MessageAbout('booking', (string) Str::uuid7()));
    SecurityNotices::sendAfterCommit($this->user, 'security.pin_locked', ['m' => 30]);

    expect(MessageLog::query()->pluck('template_key')->all())->toBe(['security.pin_locked']);
});
