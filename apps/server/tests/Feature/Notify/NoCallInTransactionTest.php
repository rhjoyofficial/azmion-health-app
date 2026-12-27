<?php

declare(strict_types=1);

use App\Core\Notify\Outbox;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsAnswer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * F4 (plan-WP-15 decision 2): no transaction is open and so no row is locked while a service is asked. A slow service would
 * otherwise hold the row, and with it whoever waits for it.
 */

it('asks the service outside every transaction: to send, to send again, and to ask', function (Pot $pot): void {
    $clock = MessageFixtures::boot();
    $sms = FakeSmsGateway::bind();
    $user = MessageFixtures::login();
    $open = DB::transactionLevel(); // the one of the test itself

    $sms->says(SmsAnswer::unknown(), SmsAnswer::refused('no_credit'), SmsAnswer::later(5), SmsAnswer::accepted('T-1'));
    app(Outbox::class)->sms(MessageFixtures::to($user, $pot));
    app(Outbox::class)->smsNow(MessageFixtures::to($user, $pot));
    app(Outbox::class)->code(MessageFixtures::NUMBER, 'Your code is 123456', 'otp.sign_in', Pot::CodeKnown, (string) Str::uuid7());
    DB::transaction(fn () => app(Outbox::class)->sms(MessageFixtures::to($user, $pot)));
    foreach (range(1, 6) as $_) {
        $clock->advance('PT5M');
        MessageFixtures::minute();
    }

    expect(count($sms->levels))->toBeGreaterThan(4)->and(array_unique($sms->levels))->toBe([$open]);
})->with([[Pot::Normal], [Pot::Urgent]]);
