<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Core\Notify\Circle;
use App\Core\Notify\LateRows;
use App\Core\Notify\MessageDelivery;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Erasure\AccountDeletedText;
use App\Modules\Foundation\Actions\TombstoneLogin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * A row that somebody wrote for a login, or about a child, while it was erased: the erasure could not see it. The delivery treats it by the
 * rule of the erasure (EndMessagesOf), and every night LateRows takes what no delivery came to. What an erasure writes itself for after
 * it, "Your account is deleted", names nobody: that is how the two are told apart. The races are in Wp15RaceTest and AccountsEraseRaceTest.
 */

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
});

/** A login that TombstoneLogin emptied. */
function lateErased(string $phone = MessageFixtures::NUMBER): User
{
    $user = MessageFixtures::login($phone);
    DB::transaction(fn () => app(TombstoneLogin::class)->handle($user, new ErasureRun('data_rights', 'data_rights.deletion_request', 'request-1', (string) Str::uuid7())));

    return $user;
}

function lateNotice(User $user, ?Person $about = null): string
{
    $id = (string) Str::uuid7();
    DB::table('notifications')->insert(['id' => $id, 'user_id' => $user->id, 'person_id' => $about?->id, 'template_key' => 'test.message', 'template_version' => 1, 'channels' => '{in_app}',
        'title' => 'Rahima', 'body_enc' => 'x', 'data' => '{}', 'created_at' => now()]);

    return $id;
}

/** A late message that a service had already, and that would be tried again. */
function lateTried(User $user, string $status): string
{
    $id = MessageLog::factory()->to(MessageFixtures::NUMBER)->create(['user_id' => $user->id, 'template_key' => 'test.message', 'pot' => 'urgent', 'about_type' => 'test_thing', 'about_id' => (string) Str::uuid7(),
        'body_enc' => 'A text.', 'provider' => 'test_company', 'status' => 'sending', 'claimed_at' => now()->subMinutes(5), 'due_at' => now()->subMinute()])->id;
    DB::table('message_logs')->where('id', $id)->update(['status' => $status]);

    return $id;
}

it('deletes a message to an erased login that no service ever had, and asks none', function (Closure $sms): void {
    $user = lateErased();
    $id = MessageFixtures::rowOnly($sms($user));

    MessageFixtures::send($id);

    expect(MessageLog::query()->whereKey($id)->exists())->toBeFalse()->and($this->sms->handed)->toBe([]);
})->with([
    'to the login' => [fn (User $user): OutgoingSms => MessageFixtures::to($user)],
    'words that go in any case' => [fn (User $user): OutgoingSms => MessageFixtures::to($user, Pot::Urgent, key: 'security.new_sign_in')],
]);

it('empties and ends a late message that carries a number or was tried before: it may be the only proof that something left', function (Closure $write, string $status, ?string $reason): void {
    $user = lateErased();
    $id = $write($user);

    expect(app(MessageDelivery::class)->take($id, again: $status === 'unknown'))->toBeNull()
        ->and(MessageFixtures::row($id))->status->toBe($status)->reason->toBe($reason)->due_at->toBeNull()
        ->user_id->toBeNull()->body_enc->toBeNull()->to_enc->toBeNull()->about_id->toBeNull()->to_masked->not->toBeNull()
        ->and($this->sms->handed)->toBe([]);
})->with([
    'to a number' => [fn (User $user): string => MessageFixtures::rowOnly(OutgoingSms::toNumber('+8801711000088', 'test.message', 'A text.', about: MessageFixtures::thing(), userId: $user->id)), 'skipped', 'erased'],
    'the service said later' => [fn (User $user): string => lateTried($user, 'waiting'), 'skipped', 'erased'],
    'the service was silent' => [fn (User $user): string => lateTried($user, 'unknown'), 'unknown', null],
]);

it('keeps what a late message says about somebody else who is under a legal hold', function (bool $byWorker): void {
    $user = lateErased();
    $patient = Person::factory()->create();
    LegalHold::factory()->create(['person_id' => $patient->id]);
    $id = MessageFixtures::rowOnly(OutgoingSms::toLogin($user->id, 'test.message', 'A text.', Pot::Normal, Circle::Login, $patient->id, MessageFixtures::thing()));

    $byWorker ? MessageFixtures::send($id) : app(LateRows::class)->end();

    expect(MessageFixtures::row($id))->status->toBe('skipped')->reason->toBe('erased')->user_id->toBeNull()
        ->person_id->toBe($patient->id)->about_type->toBe('test_thing')->body_enc->toBe('A text.')
        ->and($this->sms->handed)->toBe([])
        // Nothing names the login any more: the next night finds nothing.
        ->and(app(LateRows::class)->end())->toBe(['message_logs' => 0, 'notifications' => 0, 'scheduled_notifications' => 0]);
})->with(['the worker comes' => true, 'only the night comes' => false]);

/** A child that is erased, and the login of a parent who is not. @return array{User, Person} */
function lateChild(): array
{
    $parent = MessageFixtures::login('+8801711000055');
    $child = Person::factory()->dependant()->create(['created_by' => $parent->id, 'is_sample' => false]);
    DB::table('persons')->where('id', $child->id)->update(['erased_at' => now()]);

    return [$parent, $child->refresh()];
}

it('takes an erased child out of a late message to a parent, who stays; only a word that goes in any case still leaves', function (string $key, bool $byWorker, bool $leaves): void {
    [$parent, $child] = lateChild();
    $id = MessageFixtures::rowOnly(OutgoingSms::toLogin($parent->id, $key, 'About Tuni.', Pot::Urgent, Circle::Login, $child->id, MessageFixtures::thing()));

    if (! $byWorker) {
        expect(app(LateRows::class)->end()['message_logs'])->toBe(1)
            ->and(MessageFixtures::row($id))->person_id->toBeNull()->about_id->toBeNull()->user_id->toBe($parent->id)
            ->and(app(LateRows::class)->end()['message_logs'])->toBe(0);
    }
    MessageFixtures::send($id);

    expect(MessageFixtures::row($id))->status->toBe($leaves ? 'sent' : 'skipped')->reason->toBe($leaves ? null : 'erased')
        ->user_id->toBe($parent->id)->person_id->toBeNull()->about_id->toBeNull()->body_enc->toBeNull()
        ->and($this->sms->handed)->toHaveCount($leaves ? 1 : 0);
})->with([
    'a last notice' => ['accounts.dependant_deletion_last_notice', true, true], 'a last notice, after the night' => ['accounts.dependant_deletion_last_notice', false, true],
    'another text' => ['test.message', true, false], 'another text, by the night' => ['test.message', false, false],
]);

it('takes the late notices and planned reminders about an erased child, and those about nobody erased stay', function (): void {
    [$parent, $child] = lateChild();
    $other = Person::factory()->dependant()->create(['created_by' => $parent->id]);
    $rows = fn (Person $about): array => [
        'notice' => lateNotice($parent, $about),
        'planned' => ScheduledNotification::factory()->create(['user_id' => $parent->id, 'person_id' => $about->id])->id,
    ];
    [$late, $theirs] = [$rows($child), $rows($other)];

    expect(app(LateRows::class)->end())->toBe(['message_logs' => 0, 'notifications' => 1, 'scheduled_notifications' => 1])
        ->and(Notification::query()->pluck('id')->all())->toBe([$theirs['notice']])->not->toContain($late['notice'])
        ->and(ScheduledNotification::query()->pluck('id')->all())->toBe([$theirs['planned']]);
});

it('sends the last notice, which is written after the login was emptied and names none', function (): void {
    lateErased();
    Queue::fakeFor(fn () => app(AccountDeletedText::class)->sendAfterCommit(MessageFixtures::NUMBER, 'en'));
    $row = MessageLog::query()->where('template_key', AccountDeletedText::KEY)->sole();
    expect($row->user_id)->toBeNull()->and(app(LateRows::class)->end()['message_logs'])->toBe(0);

    MessageFixtures::send($row->id);

    expect($this->sms->handed)->toHaveCount(1)
        ->and(MessageFixtures::row($row->id)->status)->toBe('sent');
});

it('still ends, and does not delete, a message to a login without a number that is not erased', function (): void {
    $user = MessageFixtures::login();
    $id = MessageFixtures::rowOnly(MessageFixtures::to($user));
    DB::table('users')->where('id', $user->id)->update(['phone_enc' => null, 'phone_hash' => null]);

    expect(app(MessageDelivery::class)->take($id))->toBeNull()
        ->and(MessageFixtures::row($id))->status->toBe('skipped')->reason->toBe('no_number');
});

it('takes every late row in the night, whatever state it is in, and nothing of anybody else', function (): void {
    $erased = lateErased();
    $other = MessageFixtures::login('+8801711000066');
    $rows = fn (User $user): array => [
        'waits' => MessageFixtures::rowOnly(MessageFixtures::to($user)),
        'ended' => MessageLog::factory()->create(['user_id' => $user->id, 'template_key' => 'test.message', 'status' => 'skipped', 'reason' => 'no_number', 'provider' => null, 'to_hash' => null, 'to_masked' => null])->id,
        'to a number' => MessageFixtures::rowOnly(OutgoingSms::toNumber('+8801711000088', 'test.message', 'A text.', about: MessageFixtures::thing(), userId: $user->id)),
        'notice' => lateNotice($user),
        'planned' => ScheduledNotification::factory()->create(['user_id' => $user->id])->id,
    ];
    [$late, $theirs] = [$rows($erased), $rows($other)];

    expect(app(LateRows::class)->end())->toBe(['message_logs' => 3, 'notifications' => 1, 'scheduled_notifications' => 1])
        ->and(MessageLog::query()->where('user_id', $erased->id)->count())->toBe(0)
        ->and(MessageLog::query()->whereKey([$late['waits'], $late['ended']])->count())->toBe(0)
        // A row with a number keeps only the keyed hash and the masked form, as after every erasure.
        ->and(MessageFixtures::row($late['to a number']))->status->toBe('skipped')->reason->toBe('erased')->body_enc->toBeNull()->to_enc->toBeNull()
        ->and(Notification::query()->where('user_id', $erased->id)->count())->toBe(0)
        ->and(ScheduledNotification::query()->where('user_id', $erased->id)->count())->toBe(0)
        ->and(MessageLog::query()->where('user_id', $other->id)->whereNotNull('body_enc')->count())->toBe(3)
        ->and(Notification::query()->whereKey($theirs['notice'])->exists())->toBeTrue()
        ->and(ScheduledNotification::query()->whereKey($theirs['planned'])->exists())->toBeTrue()
        // The second night finds nothing.
        ->and(app(LateRows::class)->end())->toBe(['message_logs' => 0, 'notifications' => 0, 'scheduled_notifications' => 0]);
});

it('goes on until nothing is left when there is more than one batch', function (): void {
    $user = lateErased();
    lateNotice($user);
    DB::insert("INSERT INTO notifications SELECT (jsonb_populate_record(one, jsonb_build_object('id', uuidv7()))).* FROM notifications one, generate_series(1, 2100) WHERE one.user_id = ?", [$user->id]);

    expect(app(LateRows::class)->end()['notifications'])->toBe(2101)
        ->and(Notification::query()->where('user_id', $user->id)->count())->toBe(0);
});
