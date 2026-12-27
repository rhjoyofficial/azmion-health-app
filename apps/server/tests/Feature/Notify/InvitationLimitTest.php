<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsGateway;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\InvitationTexts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * `rate_limits.invite_sms`: so many invitation texts to one number, and so many notices in the app with them, whoever invites
 * (plan-WP-08 decision 14). The rows of the message log are the count, so nothing is counted that was taken back, and two inviters of one moment do not both pass
 * (Wp15RaceTest).
 */

const LIMIT_NUMBER = '+8801711000055';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    MessageFixtures::setting('rate_limits.invite_sms', ['per_phone' => [1, 1440]]);
});

/** The account of the invited number. */
function limitLogin(): User
{
    $user = MessageFixtures::login(LIMIT_NUMBER);
    Person::factory()->create(['user_id' => $user->id, 'is_sample' => false]);

    return $user;
}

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

it('counts every text that was written, whatever became of it: the notice in the app goes with it', function (string $first): void {
    $user = limitLogin();
    match ($first) {
        'sent' => null,
        'silence' => $this->sms->says(SmsAnswer::unknown(), SmsAnswer::accepted('T-1')),
        'a clear no' => $this->sms->says(SmsAnswer::refused('wrong_number'), SmsAnswer::refused('wrong_number'), SmsAnswer::refused('wrong_number'), SmsAnswer::refused('wrong_number')),
        'no service' => app()->instance(SmsGateway::class, new NoSmsGateway),
        'day limit' => MessageFixtures::parts(['normal' => 0]),
        'not gone yet', 'stopped before it left' => null,
    };
    $isWaiting = in_array($first, ['not gone yet', 'stopped before it left'], true);
    $invitation = $isWaiting ? Queue::fakeFor(fn () => limitInvite()) : limitInvite();
    if ($first === 'stopped before it left') {
        $invitation->forceFill(['status' => 'cancelled'])->save();
        app(InvitationTexts::class)->stoppedAfterCommit($invitation->id);
        MessageFixtures::send(MessageLog::query()->sole()->id);
        expect(MessageLog::query()->sole())->status->toBe('skipped')->reason->toBe('not_true_any_more');
    }
    if ($first === 'a clear no') {
        foreach (range(1, 15) as $_) {
            $this->clock->advance('PT1M');
            MessageFixtures::minute();
        }
        expect(MessageLog::query()->sole()->status)->toBe('failed');
    }

    limitInvite();

    expect(limitTexts())->toBe(1)->and(AccessFixtures::notices($user, InvitationTexts::KEY))->toBe(1)
        ->and($invitation->refresh()->sms_sent_at !== null)->toBe($first === 'sent')
        // Nobody hears that it was stopped who never had it.
        ->and(MessageLog::query()->where('template_key', InvitationTexts::STOPPED)->count())->toBe(0);
})->with(['sent', 'silence', 'not gone yet', 'a clear no', 'no service', 'day limit', 'stopped before it left']);

it('gives an account that is switched off one notice, and hands over no text', function (string $status): void {
    $user = limitLogin();
    DeletionFixtures::off(Person::query()->where('user_id', $user->id)->firstOrFail());
    if ($status === 'locked') {
        User::query()->whereKey($user->id)->update(['status' => 'locked']);
    }

    $invitations = array_map(fn () => limitInvite(), range(1, 3));

    expect(MessageLog::query()->sole())->status->toBe('skipped')->reason->toBe('switched_off')
        ->and($this->sms->handed)->toBe([])
        ->and(AccessFixtures::notices($user, InvitationTexts::KEY))->toBe($status === 'closed' ? 1 : 0)
        ->and(AccountInvitation::query()->where('status', 'pending')->whereNull('sms_sent_at')->count())->toBe(count($invitations));

    AccountInvitation::query()->whereKey($invitations[0]->id)->update(['status' => 'cancelled']);
    app(InvitationTexts::class)->stoppedAfterCommit($invitations[0]->id);
    expect(MessageLog::query()->count())->toBe(1);
})->with(['closed', 'locked']);

it('has no login that is switched off without its time: the database refuses one', function (): void {
    $user = limitLogin();

    expect(fn () => User::query()->whereKey($user->id)->update(['status' => 'closed', 'closed_at' => null]))->toThrow(QueryException::class, 'users_status_closed_at_check');
});

it('gives no notice when the text cannot be written, because nothing would count it', function (): void {
    Exceptions::fake();
    $user = limitLogin();
    DB::table('notification_templates')->where('key', InvitationTexts::KEY)->where('channel', 'sms')->update(['status' => 'retired']);

    $invitation = limitInvite();

    expect(limitTexts())->toBe(0)->and(AccessFixtures::notices($user, InvitationTexts::KEY))->toBe(0)
        ->and($invitation->refresh())->status->toBe('pending')->sms_sent_at->toBeNull();
    Exceptions::assertReported(LogicException::class);
});

it('lets the next one through when the minutes of the setting are over', function (): void {
    $user = limitLogin();
    limitInvite();
    $this->clock->advance('PT23H');
    limitInvite();
    expect(limitTexts())->toBe(1);

    $this->clock->advance('PT61M');
    limitInvite();
    expect(limitTexts())->toBe(2)->and(AccessFixtures::notices($user, InvitationTexts::KEY))->toBe(2);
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
