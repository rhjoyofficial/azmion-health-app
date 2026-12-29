<?php

declare(strict_types=1);

use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\QuietHours;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Time\DhakaTime;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * Quiet hours, 23:00 to 07:00 in Dhaka (plan-WP-15 decision 11): asked when a message leaves, not when it is written. What cannot
 * wait is never held, and what would come too late does not go.
 */

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    $this->user = MessageFixtures::login();
});

/** Sends one text at this time on a Dhaka clock and says what became of it. */
function quietSend(string $at, string $key = 'complaint.answered', Pot $pot = Pot::Normal, ?string $until = null): string
{
    test()->clock->set(DhakaTime::fromDhaka($at));
    $id = MessageFixtures::rowOnly(OutgoingSms::toLogin(test()->user->id, $key, 'A message is waiting.', $pot, about: MessageFixtures::thing(), validUntil: $until === null ? null : DhakaTime::fromDhaka($until)));
    MessageFixtures::send($id);
    $row = MessageFixtures::row($id);

    return implode(' ', array_filter([$row->status, $row->reason, $row->due_at === null ? null : 'until '.DhakaTime::toDhaka($row->due_at)->format('Y-m-d H:i:s')]));
}

it('holds an ordinary text in the quiet hours, to the second', function (string $at, string $end): void {
    expect(quietSend($at))->toBe($end);
})->with([
    ['2027-01-15 22:59:59', 'sent'],
    ['2027-01-15 23:00:00', 'waiting until 2027-01-16 07:00:00'],
    ['2027-01-15 23:59:59', 'waiting until 2027-01-16 07:00:00'],
    ['2027-01-16 00:00:00', 'waiting until 2027-01-16 07:00:00'],
    ['2027-01-16 06:59:59', 'waiting until 2027-01-16 07:00:00'],
    ['2027-01-16 07:00:00', 'sent'],
]);

it('sends it at the end of the quiet hours, once, and takes no parts before', function (): void {
    expect(quietSend('2027-01-15 23:30:00'))->toStartWith('waiting')->and($this->sms->handed)->toBe([])
        ->and((int) DB::table('sms_day_pots')->sum('parts'))->toBe(0);

    $this->clock->set(DhakaTime::fromDhaka('2027-01-16 07:00:00'));
    MessageFixtures::minute();
    MessageFixtures::minute();

    expect($this->sms->handed)->toHaveCount(1)->and((int) DB::table('sms_day_pots')->where('day', '2027-01-16')->sum('parts'))->toBe(1);
});

it('does not send what is of no use after the quiet hours', function (): void {
    expect(quietSend('2027-01-15 23:30:00', until: '2027-01-16 06:00:00'))->toBe('skipped too_late')
        ->and(quietSend('2027-01-15 23:30:00', until: '2027-01-16 07:00:00'))->toBe('skipped too_late')
        ->and(quietSend('2027-01-15 23:30:00', until: '2027-01-16 07:00:01'))->toStartWith('waiting');
});

it('never holds what cannot wait', function (string $key, Pot $pot): void {
    expect(quietSend('2027-01-16 02:00:00', $key, $pot, '2027-01-17 20:00:00'))->toBe('sent');
})->with([
    'a dangerous value' => ['health.critical_value', Pot::Critical], 'the ring of a doctor' => ['call.ringing', Pot::Urgent], 'the code of an invitation' => ['call.invited', Pot::Urgent],
    'the alarm for danger words' => ['support.alarm', Pot::NightAlarm], 'a warning about the login' => ['security.pin_locked', Pot::Urgent],
    'a consult just confirmed' => ['booking.confirmed', Pot::Normal], 'the reminder of an hour' => ['booking.reminder_hour', Pot::Normal],
    'the reminder of ten minutes' => ['booking.reminder_soon', Pot::Normal], 'a doctor with a new booking' => ['booking.doctor_new', Pot::Normal],
]);

it('holds the reminder of a day, news of a payment, an invitation, and whatever nobody has thought of', function (string $key): void {
    expect(quietSend('2027-01-16 02:00:00', $key, until: '2027-01-17 20:00:00'))->toStartWith('waiting');
})->with(['booking.reminder_day', 'payment.news', 'support.news', 'accounts.invitation_stopped', 'something.new']);

it('holds a changed consult only when it is not in the coming morning', function (string $at, string $consult, bool $held): void {
    $end = quietSend($at, 'booking.moved', until: $consult);

    expect(str_starts_with($end, 'waiting'))->toBe($held)->and($held || $end === 'sent')->toBeTrue();
})->with([
    'before midnight, consult in the morning' => ['2027-01-15 23:30:00', '2027-01-16 11:59:00', false],
    'before midnight, consult at noon' => ['2027-01-15 23:30:00', '2027-01-16 12:00:00', true],
    'after midnight, consult the same morning' => ['2027-01-16 01:00:00', '2027-01-16 09:00:00', false],
    'after midnight, consult the same evening' => ['2027-01-16 01:00:00', '2027-01-16 20:00:00', true],
    'after midnight, consult the next morning' => ['2027-01-16 01:00:00', '2027-01-17 09:00:00', true],
]);

it('is asked at every try: a second try in the night waits as well', function (): void {
    $this->sms->says(SmsAnswer::refused('no_credit'), SmsAnswer::accepted('T-1'));
    $this->clock->set(DhakaTime::fromDhaka('2027-01-15 22:59:50'));
    $id = MessageFixtures::rowOnly(OutgoingSms::toLogin($this->user->id, 'complaint.answered', 'A message is waiting.', Pot::Normal, about: MessageFixtures::thing()));
    MessageFixtures::send($id);
    $this->clock->advance('PT1M');
    MessageFixtures::minute();

    expect(MessageFixtures::row($id))->status->toBe('waiting')->attempts->toBe(1)->and($this->sms->handed)->toHaveCount(1);
});

it('follows the setting, also hours that do not cross midnight, and none', function (string $from, string $to, string $at, ?string $end): void {
    MessageFixtures::setting('notifications.quiet_hours', ['from' => $from, 'to' => $to]);

    $until = app(QuietHours::class)->endsAt(DhakaTime::fromDhaka($at));
    expect($until === null ? null : DhakaTime::toDhaka($until)->format('Y-m-d H:i'))->toBe($end);
})->with([
    ['01:00', '05:30', '2027-01-16 00:59', null], ['01:00', '05:30', '2027-01-16 01:00', '2027-01-16 05:30'], ['01:00', '05:30', '2027-01-16 05:30', null],
    ['22:00', '06:00', '2027-01-15 22:00', '2027-01-16 06:00'], ['22:00', '22:00', '2027-01-15 22:00', null],
]);
