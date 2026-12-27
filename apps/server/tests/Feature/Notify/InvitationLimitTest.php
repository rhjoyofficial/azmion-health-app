<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsGateway;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\InvitationTexts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * `rate_limits.invite_sms`: so many invitation texts to one number, whoever invites (plan-WP-08 decision 14). The rows of the
 * message log are the count, so nothing is counted that was taken back, and two inviters of one moment do not both pass
 * (Wp15RaceTest).
 */

const LIMIT_NUMBER = '+8801711000055';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    MessageFixtures::setting('rate_limits.invite_sms', ['per_phone' => [1, 1440]]);
});

function limitInvite(): AccountInvitation
{
    $hash = BlindIndex::of(BlindIndex::PHONE, LIMIT_NUMBER);
    $invitation = AccountInvitation::factory()->create(['phone_hash' => $hash, 'status' => 'pending', 'expires_at' => now()->addDays(7)]);
    app(InvitationTexts::class)->sendAfterCommit($invitation->id, LIMIT_NUMBER, $hash);

    return $invitation;
}

function limitTexts(): int
{
    return MessageLog::query()->where('template_key', InvitationTexts::KEY)->count();
}

it('counts a text that reached them, may have or still will, and no other', function (string $first, bool $counts): void {
    match ($first) {
        'sent' => null,
        'silence' => $this->sms->says(SmsAnswer::unknown(), SmsAnswer::accepted('T-1')),
        'a clear no' => $this->sms->says(SmsAnswer::refused('wrong_number'), SmsAnswer::refused('wrong_number'), SmsAnswer::refused('wrong_number'), SmsAnswer::refused('wrong_number')),
        'no service' => app()->instance(SmsGateway::class, new NoSmsGateway),
        'not gone yet' => null,
    };
    $first === 'not gone yet' ? Queue::fakeFor(fn () => limitInvite()) : limitInvite();
    if ($first === 'a clear no') {
        foreach (range(1, 15) as $_) {
            $this->clock->advance('PT1M');
            MessageFixtures::minute();
        }
        expect(MessageLog::query()->sole()->status)->toBe('failed');
    }

    limitInvite();

    expect(limitTexts())->toBe($counts ? 1 : 2);
})->with([['sent', true], ['silence', true], ['not gone yet', true], ['a clear no', false], ['no service', false]]);

it('lets the next one through when the minutes of the setting are over', function (): void {
    limitInvite();
    $this->clock->advance('PT23H');
    limitInvite();
    expect(limitTexts())->toBe(1);

    $this->clock->advance('PT61M');
    limitInvite();
    expect(limitTexts())->toBe(2);
});

it('follows the number of the setting', function (): void {
    MessageFixtures::setting('rate_limits.invite_sms', ['per_phone' => [2, 60]]);

    foreach (range(1, 3) as $_) {
        limitInvite();
    }

    expect(limitTexts())->toBe(2);
});

it('counts nothing for an invitation that was taken back, and no other text to that number', function (): void {
    rescue(fn () => DB::transaction(function (): void {
        limitInvite();

        throw new RuntimeException('taken back');
    }), report: false);
    MessageLog::factory()->create(['to_hash' => BlindIndex::of(BlindIndex::PHONE, LIMIT_NUMBER), 'template_key' => 'staff.invite']);

    limitInvite();

    expect(limitTexts())->toBe(1);
});
