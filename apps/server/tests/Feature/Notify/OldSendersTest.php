<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsGateway;
use App\Models\User;
use App\Modules\Accounts\Jobs\NoteInvitationTextedJob;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\Erasure\AccountDeletedText;
use App\Modules\Accounts\Support\InvitationTexts;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffTexts;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;

/*
 * The senders of before (plan-WP-15, "The 28 SMS of today"): each text is a row of the transaction that caused it, with the pot
 * and the receiver of the table, and a lost worker or a lost queue loses none. The texts of a deletion and of a number move stand in
 * DeletionNoticesTest and OwnerWarnedTest.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->phone = (string) $this->user->phone_enc;
});

function oldInvitation(string $phone, array $values = []): AccountInvitation
{
    return AccountInvitation::factory()->create($values + ['phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone), 'status' => 'pending', 'expires_at' => now()->addDays(7)]);
}

/** Writes one text as its sender does. */
function oldSend(string $key): void
{
    $phone = test()->phone;
    $user = test()->user;
    match (true) {
        $key === 'accounts.account_deleted' => app(AccountDeletedText::class)->sendAfterCommit($phone, 'en'),
        $key === 'accounts.invitation_received' => app(InvitationTexts::class)->sendAfterCommit(oldInvitation($phone)->id, $phone, BlindIndex::of(BlindIndex::PHONE, $phone)),
        $key === 'security.phone_change_not_me' => SecurityNotices::toOldNumber($user, '+8801911000001', 'https://dorodi.test/freeze/abc'),
        str_starts_with($key, 'staff.') => StaffTexts::sendAfterCommit($user, $phone, $key, ['hours' => 24, 'link' => 'https://dorodi.test/admin/sign-in']),
        default => SecurityNotices::sendAfterCommit($user, $key, ['device' => 'Chrome on Windows', 'm' => 30, 'hours' => 24]),
    };
}

function oldRow(string $key): ?MessageLog
{
    return MessageLog::query()->where('channel', 'sms')->where('template_key', $key)->first();
}

dataset('old senders', [
    'accounts.account_deleted' => ['accounts.account_deleted', 'urgent', 'number', false],
    'accounts.invitation_received' => ['accounts.invitation_received', 'normal', 'number', true],
    'security.new_sign_in' => ['security.new_sign_in', 'urgent', 'login', true],
    'security.pin_locked' => ['security.pin_locked', 'urgent', 'login', true],
    'security.phone_changed' => ['security.phone_changed', 'urgent', 'login', true],
    'security.own_second_step_reset' => ['security.own_second_step_reset', 'urgent', 'login', true],
    'security.payout_account_changed' => ['security.payout_account_changed', 'urgent', 'login', true],
    'security.wallet_payout_asked' => ['security.wallet_payout_asked', 'urgent', 'login', true],
    'security.phone_change_not_me' => ['security.phone_change_not_me', 'urgent', 'number', true],
    'staff.invite' => ['staff.invite', 'urgent', 'number', true],
    'staff.phone_changed_old' => ['staff.phone_changed_old', 'urgent', 'number', true],
    'staff.phone_changed_new' => ['staff.phone_changed_new', 'urgent', 'number', true],
]);

it('writes the text in the transaction that causes it, and it is sent when its job is lost', function (string $key, string $pot, string $circle, bool $namesLogin): void {
    Queue::fakeFor(function () use ($key): void {
        rescue(fn () => DB::transaction(function () use ($key): void {
            oldSend($key);

            throw new RuntimeException('the change is taken back');
        }), report: false);
        expect(oldRow($key))->toBeNull();

        DB::transaction(function () use ($key): void {
            oldSend($key);
            expect(oldRow($key))->not->toBeNull();
        });
    });

    expect(oldRow($key))->status->toBe('queued')->pot->toBe($pot)->circle->toBe($circle)->user_id->toBe($namesLogin ? $this->user->id : null)
        ->template_version->not->toBeNull()->and($this->sms->handed)->toBe([]);

    $this->clock->advance('PT1M');
    MessageFixtures::minute();

    expect(oldRow($key)?->status)->toBe('sent')->and($this->sms->numbers())->toBe([$key === 'security.phone_change_not_me' ? '+8801911000001' : $this->phone])
        ->and($this->sms->handed[0]->body)->not->toContain('{{');
})->with('old senders');

it('stops nothing when there are no words, or no service', function (string $key): void {
    app()->instance(SmsGateway::class, new NoSmsGateway);
    DB::transaction(fn () => oldSend($key));
    expect(oldRow($key))->status->toBe('skipped')->reason->toBe('no_service');

    DB::table('message_logs')->delete();
    DB::table('notification_templates')->where('key', $key)->where('channel', 'sms')->update(['status' => 'retired']);
    AccountInvitation::query()->delete();
    DB::transaction(fn () => oldSend($key));
    expect(oldRow($key))->toBeNull();
})->with('old senders');

it('keeps no link that opens something after the text to the old number has ended', function (SmsAnswer $answer, string $status): void {
    $this->sms->says($answer);
    oldSend('security.phone_change_not_me');
    foreach (range(1, 15) as $_) {
        $this->clock->advance('PT1M');
        MessageFixtures::minute();
    }

    expect(oldRow('security.phone_change_not_me'))->status->toBe($status)->body_enc->toBeNull();
})->with([[SmsAnswer::accepted('T-1'), 'sent'], [SmsAnswer::refused('no_credit'), 'failed'], [SmsAnswer::unknown(), 'unknown']]);

it('tells an account that is switched off about its safety, and of no invitation', function (): void {
    Queue::fakeFor(fn () => array_map(fn (string $key) => oldSend($key), ['security.pin_locked', 'accounts.invitation_received']));
    DeletionFixtures::off($this->person, $this->user);
    $this->clock->advance('PT1M');
    MessageFixtures::minute();

    expect(oldRow('security.pin_locked')?->status)->toBe('sent')
        ->and(oldRow('accounts.invitation_received'))->status->toBe('skipped')->reason->toBe('switched_off');
});

describe('an invitation', function (): void {
    beforeEach(function (): void {
        $this->new = '+8801911000001';
        $this->hash = BlindIndex::of(BlindIndex::PHONE, $this->new);
        $this->invitation = oldInvitation($this->new);
        $this->texts = app(InvitationTexts::class);
    });

    it('is told once', function (): void {
        $this->texts->sendAfterCommit($this->invitation->id, $this->new, $this->hash);
        $this->texts->sendAfterCommit($this->invitation->id, $this->new, $this->hash);

        expect($this->sms->numbers())->toBe([$this->new]);
    });

    it('knows when its text left, also when that was a later try', function (SmsAnswer $first, bool $known): void {
        $this->sms->says($first, SmsAnswer::accepted('T-2'));
        $this->texts->sendAfterCommit($this->invitation->id, $this->new, $this->hash);
        expect($this->invitation->refresh()->sms_sent_at !== null)->toBe($known);
        $this->clock->advance('PT1M');
        MessageFixtures::minute();
        NoteInvitationTextedJob::dispatchSync();

        $row = oldRow('accounts.invitation_received');
        expect($row?->status)->toBe('sent')->and($this->invitation->refresh()->sms_sent_at?->equalTo($row?->sent_at))->toBeTrue();
    })->with(['at once' => [SmsAnswer::accepted('T-1'), true], 'after a no' => [SmsAnswer::refused('no_credit'), false]]);

    it('is not told of any more once it has ended', function (string $why): void {
        Queue::fakeFor(fn () => $this->texts->sendAfterCommit($this->invitation->id, $this->new, $this->hash));
        $this->invitation->forceFill($why === 'stopped' ? ['status' => 'cancelled'] : ['expires_at' => $this->clock->now()->addSecond()])->save();
        $this->clock->advance('PT1M');
        MessageFixtures::minute();

        expect(oldRow('accounts.invitation_received'))->status->toBe('skipped')->reason->toBe('not_true_any_more')->and($this->sms->handed)->toBe([]);
    })->with(['stopped', 'over']);

    it('says that it was stopped only to somebody who may have heard of it', function (string $became, bool $told): void {
        $user = User::factory()->withPhone($this->new)->create()->refresh();
        match ($became) {
            'handed over' => $this->texts->sendAfterCommit($this->invitation->id, $this->new, $this->hash),
            'nobody knows' => [$this->sms->says(SmsAnswer::unknown(), SmsAnswer::accepted('T-1')), $this->texts->sendAfterCommit($this->invitation->id, $this->new, $this->hash)],
            'still waiting' => Queue::fakeFor(fn () => $this->texts->sendAfterCommit($this->invitation->id, $this->new, $this->hash)),
            'silent' => null,
        };
        $this->invitation->forceFill(['status' => 'cancelled'])->save();
        $this->texts->stoppedAfterCommit($this->invitation->id);

        $row = oldRow('accounts.invitation_stopped');
        expect($row !== null)->toBe($told);
        if ($told) {
            expect($row)->pot->toBe('normal')->user_id->toBe($user->id)->circle->toBe('login')->status->toBe('sent');
        }
    })->with([['handed over', true], ['nobody knows', true], ['still waiting', false], ['silent', false]]);

    it('stays silent over the limit of texts to one number, and says nothing in the app either', function (): void {
        MessageFixtures::setting('rate_limits.invite_sms', ['per_phone' => [1, 1440]]);
        $user = User::factory()->withPhone($this->new)->create()->refresh();
        $this->texts->sendAfterCommit($this->invitation->id, $this->new, $this->hash);
        $second = oldInvitation($this->new);
        $this->texts->sendAfterCommit($second->id, $this->new, $this->hash);

        expect(MessageLog::query()->where('to_hash', Bytea::literal($this->hash))->count())->toBe(1)
            ->and(AccessFixtures::notices($user, 'accounts.invitation_received'))->toBe(1);
    });

    it('is looked at every five minutes', function (): void {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => $event->description === NoteInvitationTextedJob::class);

        expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('*/5 * * * *');
    });
});
