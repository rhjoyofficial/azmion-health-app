<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Core\Notify\LateRows;
use App\Core\Notify\MessageDelivery;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Models\User;
use App\Modules\Accounts\Support\Erasure\AccountDeletedText;
use App\Modules\Foundation\Actions\TombstoneLogin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * A row that somebody wrote for a login while it was erased, and that was committed after the erasure: the erasure could not see it. The
 * delivery deletes it instead of ending it, and every night LateRows takes what no delivery came to. What an erasure writes itself for
 * after it, "Your account is deleted", names no login: that is how the two are told apart. The race itself is in Wp15RaceTest.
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

function lateNotice(User $user): string
{
    $id = (string) Str::uuid7();
    DB::table('notifications')->insert(['id' => $id, 'user_id' => $user->id, 'template_key' => 'test.message', 'template_version' => 1, 'channels' => '{in_app}',
        'title' => 'Rahima', 'body_enc' => 'x', 'data' => '{}', 'created_at' => now()]);

    return $id;
}

it('deletes a message to an erased login instead of ending it, and asks no service', function (Closure $sms): void {
    $user = lateErased();
    $id = MessageFixtures::rowOnly($sms($user));

    MessageFixtures::send($id);

    expect(MessageLog::query()->whereKey($id)->exists())->toBeFalse()->and($this->sms->handed)->toBe([]);
})->with([
    'to the login' => [fn (User $user): OutgoingSms => MessageFixtures::to($user)],
    'words that go in any case' => [fn (User $user): OutgoingSms => MessageFixtures::to($user, Pot::Urgent, key: 'security.new_sign_in')],
    'to a number, about the login' => [fn (User $user): OutgoingSms => OutgoingSms::toNumber('+8801711000088', 'test.message', 'A text.', about: MessageFixtures::thing(), userId: $user->id)],
]);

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

it('finds the erased logins and their rows by an index', function (string $which, array $indexes): void {
    $sql = (string) constant(LateRows::class."::{$which}");
    DB::statement('SET LOCAL enable_seqscan = off');
    $values = $which === 'LOGINS' ? ['00000000-0000-0000-0000-000000000000', 1000] : [1000];
    $plan = collect(DB::select("EXPLAIN {$sql}", $values))->pluck('QUERY PLAN')->implode("\n");

    foreach ($indexes as $index) {
        expect($plan)->toMatch($index);
    }
})->with([
    'messages' => ['LOGINS', ['/users_erased_index/', '/message_logs_\w*user_id\w*idx|message_logs_user_index/']],
    'notices' => ['NOTICES', ['/users_erased_index/', '/notifications_\w*user_id\w*idx|notifications_user_created_index/']],
    'planned' => ['PLANNED', ['/users_erased_index/', '/scheduled_notifications_user_id_index/']],
]);
