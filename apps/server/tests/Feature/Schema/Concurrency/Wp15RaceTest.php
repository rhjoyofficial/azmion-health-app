<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\DataRights\ErasureRun;
use App\Core\Notify\AskAgain;
use App\Core\Notify\BesideTheChange;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\EndMessagesOf;
use App\Core\Notify\LateRows;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\MessageDelivery;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\Pots;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\InvitationTexts;
use App\Modules\Foundation\Actions\TombstoneLogin;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\DeletionFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\RacePair;

/*
 * The races of the messages (plan-WP-15, N1 to N6 and N11 to N13), two connections that commit.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    $this->pair->committed(fn () => (new NotificationTemplateSeeder)->run());
});

afterEach(function (): void {
    // Two tables without an id of their own, which down() does not find.
    $this->pair->committed(function (): void {
        DB::table('sms_day_pots')->where('day', '2027-01-15')->delete();
        DB::table('notice_keys')->where('key', 'like', 'test.message:%')->delete();
    });
    $this->pair->down();
});

const WP15_NUMBER = '+8801711000077';

function wp15Invite(): string
{
    app()->forgetScopedInstances();
    $hash = BlindIndex::of(BlindIndex::PHONE, WP15_NUMBER);
    $invitation = AccountInvitation::factory()->create(['phone_hash' => $hash, 'status' => 'pending', 'expires_at' => now()->addDays(7)]);
    app(InvitationTexts::class)->sendAfterCommit($invitation->id, WP15_NUMBER, $hash);

    return 'invited';
}

/*
 * READ COMMITTED only, at which the app runs: the second one takes the lock and then reads what the first one committed. A
 * transaction at REPEATABLE READ would read its old view.
 */
it('two people invite one number at one moment: both invitations stand, one text goes', function (): void {
    $answer = $this->pair->race('READ COMMITTED', wp15Invite(...), wp15Invite(...));

    expect($answer)->toBe(['waited' => true, 'value' => 'invited', 'error' => null])
        ->and($this->pair->on(fn (): int => MessageLog::query()->where('template_key', InvitationTexts::KEY)->count()))->toBe(1)
        ->and($this->pair->on(fn (): int => AccountInvitation::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, WP15_NUMBER)))->count()))->toBe(2);
});

it('runs the change again, and its text with it, after an error that a second run can heal', function (): void {
    $runs = 0;
    $written = $this->pair->on(function () use (&$runs): int {
        $user = User::factory()->create();
        DB::transaction(function () use ($user, &$runs): void {
            $runs++;
            BesideTheChange::write(function () use ($user, $runs): void {
                app(Outbox::class)->sms(MessageFixtures::to($user, Pot::Urgent));
                if ($runs === 1) {
                    DB::statement("DO $$ BEGIN RAISE EXCEPTION 'could not serialize' USING ERRCODE = '40001'; END $$");
                }
            });
        }, 2);

        return MessageLog::query()->where('user_id', $user->id)->count();
    });

    expect($runs)->toBe(2)->and($written)->toBe(1);
});

/** A text about an invitation, true as long as that one waits: it stands for a ring, a booking, a reminder. */
function wp15Row(User $user, AccountInvitation $thing, Pot $pot = Pot::Urgent, ?string $once = null, bool $mustArrive = false): string
{
    return MessageFixtures::rowOnly(OutgoingSms::toLogin($user->id, 'test.message', 'A message is waiting.', $pot,
        about: new MessageAbout('race_thing', $thing->id), once: $once, mustArrive: $mustArrive));
}

/** @return array{User, AccountInvitation} committed */
function wp15Thing(RacePair $pair): array
{
    FakeSmsGateway::bind();
    app(AskAgain::class)->about('race_thing', fn (): StillTrue => new class implements StillTrue
    {
        public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
        {
            return AccountInvitation::query()->whereKey($id)->where('status', 'pending')->exists();
        }
    });

    return $pair->committed(function (): array {
        $user = User::factory()->withPhone(MessageFixtures::NUMBER)->create();
        Person::factory()->create(['user_id' => $user->id, 'is_sample' => false]);

        return [$user, AccountInvitation::factory()->create(['status' => 'pending'])];
    });
}

function wp15IsTaken(string $id): bool
{
    return app(MessageDelivery::class)->take($id) !== null;
}

function wp15State(RacePair $pair, string $id): string
{
    return $pair->on(function () use ($id): string {
        $row = MessageFixtures::row($id);

        return $row->status.($row->reason === null ? '' : " {$row->reason}");
    });
}

function wp15Is(AccountInvitation $thing, string $status): string
{
    AccountInvitation::query()->whereKey($thing->id)->toBase()->update(['status' => $status]);

    return $status;
}

/** The deletion of this person is accepted: the login closes with it. */
function wp15Close(User $user): string
{
    DeletionFixtures::off(Person::query()->where('user_id', $user->id)->firstOrFail());

    return 'closed';
}

it('N1: two workers take one message: one has it', function (string $level): void {
    [$user, $thing] = wp15Thing($this->pair);
    $id = $this->pair->committed(fn (): string => wp15Row($user, $thing));
    $answer = $this->pair->raceThenAgain($level, fn () => wp15IsTaken($id), fn (): bool => wp15IsTaken($id));

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])->and(wp15State($this->pair, $id))->toBe('sending')
        ->and($this->pair->on(fn () => DB::table('sms_day_pots')->where('day', '2027-01-15')->where('pot', 'urgent')->value('messages')))->toBe(1);
})->with(RacePair::LEVELS);

it('N2: one event told twice at one moment: one row', function (string $level): void {
    [$user, $thing] = wp15Thing($this->pair);
    $tell = fn (): ?string => app(Outbox::class)->sms(OutgoingSms::toLogin($user->id, 'test.message', 'A message is waiting.', Pot::Urgent,
        about: new MessageAbout('race_thing', $thing->id), once: "test.message:{$thing->id}"));
    $answer = $this->pair->raceThenAgain($level, $tell, $tell);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => null])
        ->and($this->pair->on(fn (): int => MessageLog::query()->where('user_id', $user->id)->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('N3: two messages and room for one: one goes, and the pot is not above its ceiling', function (string $level): void {
    [$user, $thing] = wp15Thing($this->pair);
    $ceiling = $this->pair->on(fn (): int => app(Pots::class)->today()['urgent']['ceiling']);
    [$one, $two] = $this->pair->committed(function () use ($user, $thing, $ceiling): array {
        DB::table('sms_day_pots')->insert(['day' => '2027-01-15', 'pot' => 'urgent', 'parts' => $ceiling - 1, 'messages' => 1]);

        return [wp15Row($user, $thing), wp15Row($user, $thing)];
    });
    $answer = $this->pair->raceThenAgain($level, fn () => wp15IsTaken($one), fn (): bool => wp15IsTaken($two));

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and([wp15State($this->pair, $one), wp15State($this->pair, $two)])->toBe(['sending', 'skipped day_limit'])
        ->and($this->pair->on(fn () => DB::table('sms_day_pots')->where('day', '2027-01-15')->where('pot', 'urgent')->value('parts')))->toBe($ceiling);
})->with(RacePair::LEVELS);

it('N4: it becomes true again just after the old text ended as not true: it is told again', function (string $level): void {
    [$user, $thing] = wp15Thing($this->pair);
    $once = "test.message:{$thing->id}:18:00";
    $old = $this->pair->committed(fn (): string => wp15Row($user, $thing, once: $once));
    $this->pair->committed(fn () => wp15Is($thing, 'cancelled'));
    $answer = $this->pair->raceThenAgain($level, fn () => wp15IsTaken($old), function () use ($user, $thing, $once): string {
        wp15Is($thing, 'pending');

        return wp15Row($user, $thing, once: $once);
    });

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and($answer['value'])->toBeString()
        ->and(wp15State($this->pair, $old))->toBe('skipped not_true_any_more')->and(wp15State($this->pair, $answer['value']))->toBe('queued');
})->with(RacePair::LEVELS);

/*
 * READ COMMITTED only, at which the app runs: the worker waits for the change and then reads what it wrote.
 */
it('N4: it becomes true again just before the old text ends: the old text goes', function (): void {
    [$user, $thing] = wp15Thing($this->pair);
    $once = "test.message:{$thing->id}:18:00";
    $old = $this->pair->committed(fn (): string => wp15Row($user, $thing, once: $once));
    $this->pair->committed(fn () => wp15Is($thing, 'cancelled'));
    $new = null;
    $answer = $this->pair->race('READ COMMITTED', function () use ($user, $thing, $once, &$new): void {
        wp15Is($thing, 'pending');
        $new = app(Outbox::class)->sms(OutgoingSms::toLogin($user->id, 'test.message', 'A message is waiting.', Pot::Urgent, about: new MessageAbout('race_thing', $thing->id), once: $once));
    }, fn (): bool => wp15IsTaken($old));

    expect($new)->toBeNull()->and($answer)->toBe(['waited' => true, 'value' => true, 'error' => null])->and(wp15State($this->pair, $old))->toBe('sending');
});

it('N5 and N13: taken while its login is switched off: it left just before, or it ends, and nobody waits', function (string $level, bool $mustArrive): void {
    [$user, $thing] = wp15Thing($this->pair);
    $before = $this->pair->committed(fn (): string => wp15Row($user, $thing, mustArrive: $mustArrive));
    $answer = $this->pair->race($level, fn () => wp15Close($user), fn (): bool => wp15IsTaken($before));
    expect($answer)->toBe(['waited' => false, 'value' => true, 'error' => null]);

    $after = $this->pair->committed(fn (): string => wp15Row($user, $thing, mustArrive: $mustArrive));
    expect($this->pair->committed(fn (): bool => wp15IsTaken($after)))->toBeFalse()->and(wp15State($this->pair, $after))->toBe('skipped switched_off');
})->with(RacePair::LEVELS)->with(['ordinary' => false, 'must arrive' => true]);

it('N5 and N13, the other way round: the login is switched off while its message is taken', function (string $level): void {
    [$user, $thing] = wp15Thing($this->pair);
    $id = $this->pair->committed(fn (): string => wp15Row($user, $thing, mustArrive: true));
    $answer = $this->pair->race($level, fn () => wp15IsTaken($id), fn (): string => wp15Close($user));

    expect($answer)->toBe(['waited' => false, 'value' => 'closed', 'error' => null])->and(wp15State($this->pair, $id))->toBe('sending');
})->with(RacePair::LEVELS);

it('N6 and N11: answered or moved while its text is taken: nothing leaves once that is committed', function (string $level): void {
    [$user, $thing] = wp15Thing($this->pair);
    [$before, $after] = $this->pair->committed(fn (): array => [wp15Row($user, $thing), wp15Row($user, $thing)]);

    expect($this->pair->race($level, fn () => wp15Is($thing, 'cancelled'), fn (): bool => wp15IsTaken($before)))->toBe(['waited' => false, 'value' => true, 'error' => null])
        ->and($this->pair->committed(fn (): bool => wp15IsTaken($after)))->toBeFalse()
        ->and(wp15State($this->pair, $after))->toBe('skipped not_true_any_more');
})->with(RacePair::LEVELS);

it('N12: the worker comes back while somebody looks after its message: what the service said stands, and nothing goes twice', function (string $level, bool $isWorkerFirst): void {
    [$user, $thing] = wp15Thing($this->pair);
    $id = $this->pair->committed(fn (): string => wp15Row($user, $thing, Pot::Normal));
    $taken = $this->pair->committed(fn () => app(MessageDelivery::class)->take($id));
    $this->clock->advance('PT3M');
    $worker = fn (): string => app(MessageDelivery::class)->write($taken, SmsAnswer::accepted('ref-1'))->value;
    $lookAfter = function () use ($id): string {
        app(MessageDelivery::class)->giveUp($id);

        return 'looked';
    };
    $answer = $isWorkerFirst ? $this->pair->raceThenAgain($level, $worker, $lookAfter) : $this->pair->raceThenAgain($level, $lookAfter, $worker);

    expect($answer)->toBe(['waited' => true, 'value' => $isWorkerFirst ? 'looked' : 'sent', 'error' => null])
        ->and(wp15State($this->pair, $id))->toBe('sent')
        ->and($this->pair->committed(fn () => app(MessageDelivery::class)->take($id, again: true)))->toBeNull();
})->with(RacePair::LEVELS)->with(['the worker first' => true, 'the look first' => false]);

it('N12: the first worker comes back while the second try is taken: the row belongs to the second try', function (string $level): void {
    [$user, $thing] = wp15Thing($this->pair);
    $id = $this->pair->committed(fn (): string => wp15Row($user, $thing));
    $taken = $this->pair->committed(fn () => app(MessageDelivery::class)->take($id));
    $this->clock->advance('PT3M');
    $this->pair->committed(fn () => app(MessageDelivery::class)->giveUp($id));
    $answer = $this->pair->raceThenAgain($level,
        fn (): bool => app(MessageDelivery::class)->take($id, again: true) !== null,
        fn (): string => app(MessageDelivery::class)->write($taken, SmsAnswer::accepted('ref-1'))->value);

    expect($answer)->toBe(['waited' => true, 'value' => 'sending', 'error' => null])->and(wp15State($this->pair, $id))->toBe('sending');
})->with(RacePair::LEVELS);

it('an erasure while a worker asks the service: the answer stands, and nothing of the person stays', function (string $level, string $order): void {
    [$user, $thing] = wp15Thing($this->pair);
    $id = $this->pair->committed(fn (): string => wp15Row($user, $thing));
    $erase = function () use ($user): string {
        app(EndMessagesOf::class)->erased((string) Str::uuid7(), $user->id, null);

        return 'erased';
    };
    if ($order === 'taken, then erased') {
        $answer = $this->pair->raceThenAgain($level, fn () => wp15IsTaken($id), $erase);
    } else {
        $taken = $this->pair->committed(fn () => app(MessageDelivery::class)->take($id));
        $worker = fn (): string => app(MessageDelivery::class)->write($taken, SmsAnswer::accepted('ref-1'))->value;
        $answer = $order === 'erased, then answered' ? $this->pair->raceThenAgain($level, $erase, $worker) : $this->pair->raceThenAgain($level, $worker, $erase);
    }
    $row = $this->pair->on(fn (): MessageLog => MessageFixtures::row($id));

    expect($answer)->toBe(['waited' => true, 'value' => $order === 'erased, then answered' ? 'sent' : 'erased', 'error' => null])
        ->and($row->status)->toBe($order === 'taken, then erased' ? 'sending' : 'sent')
        ->and([$row->user_id, $row->about_id, $row->body_enc, $row->to_enc])->toBe([null, null, null, null]);
})->with(RacePair::LEVELS)->with(['taken, then erased', 'erased, then answered', 'answered, then erased']);

/** @return Closure(): string the whole erasure of a login without a person */
function wp15EraseLogin(User $user): Closure
{
    return function () use ($user): string {
        app()->forgetScopedInstances();
        app(TombstoneLogin::class)->handle($user, new ErasureRun('data_rights', 'data_rights.deletion_request', 'race', (string) Str::uuid7()));

        return 'erased';
    };
}

/** @return array{messages: int, notices: int, planned: int} what still names this login */
function wp15RowsOf(RacePair $pair, User $user): array
{
    return $pair->on(fn (): array => [
        'messages' => MessageLog::query()->where('user_id', $user->id)->count(),
        'notices' => DB::table('notifications')->where('user_id', $user->id)->count(),
        'planned' => ScheduledNotification::query()->where('user_id', $user->id)->count(),
    ]);
}

it('a message written before the erasure and committed after it: nothing of the person stays, also when no worker comes', function (string $level, bool $workerComes): void {
    $user = $this->pair->committed(fn (): User => User::factory()->withPhone(WP15_NUMBER)->create());
    $id = '';
    $answer = $this->pair->race($level, function () use ($user, &$id): void {
        $id = MessageFixtures::rowOnly(MessageFixtures::to($user));
        DB::table('notifications')->insert(['id' => (string) Str::uuid7(), 'user_id' => $user->id, 'template_key' => 'test.message', 'template_version' => 1,
            'channels' => '{in_app}', 'title' => 'Rahima', 'body_enc' => 'x', 'data' => '{}', 'created_at' => now()]);
    }, wp15EraseLogin($user));

    // The erasure waited for nobody and could not see the rows: they are there after it.
    expect($answer)->toBe(['waited' => false, 'value' => 'erased', 'error' => null])
        ->and(wp15RowsOf($this->pair, $user))->toBe(['messages' => 1, 'notices' => 1, 'planned' => 0]);

    if ($workerComes) {
        expect($this->pair->committed(fn () => app(MessageDelivery::class)->take($id)))->toBeNull()
            ->and($this->pair->on(fn (): bool => MessageLog::query()->whereKey($id)->exists()))->toBeFalse();
    }
    expect($this->pair->on(fn (): array => app(LateRows::class)->end()))->toBe(['message_logs' => $workerComes ? 0 : 1, 'notifications' => 1, 'scheduled_notifications' => 0])
        ->and($this->pair->on(fn (): bool => MessageLog::query()->whereKey($id)->exists()))->toBeFalse()
        ->and(wp15RowsOf($this->pair, $user))->toBe(['messages' => 0, 'notices' => 0, 'planned' => 0]);
})->with(RacePair::LEVELS)->with(['a worker comes' => true, 'only the night comes' => false]);

it('a planned reminder that is written while the erasure runs goes in the night', function (string $level): void {
    $user = $this->pair->committed(fn (): User => User::factory()->withPhone(WP15_NUMBER)->create());
    $answer = $this->pair->raceThenAgain($level, wp15EraseLogin($user), function () use ($user): string {
        ScheduledNotification::factory()->create(['user_id' => $user->id]);

        return 'planned';
    });

    // The foreign key does not make it wait: the erasure changes no column of a whole unique index of `users`.
    expect($answer)->toBe(['waited' => false, 'value' => 'planned', 'error' => null])
        ->and(wp15RowsOf($this->pair, $user)['planned'])->toBe(1)
        ->and($this->pair->on(fn (): array => app(LateRows::class)->end()))->toBe(['message_logs' => 0, 'notifications' => 0, 'scheduled_notifications' => 1])
        ->and(wp15RowsOf($this->pair, $user))->toBe(['messages' => 0, 'notices' => 0, 'planned' => 0]);
})->with(RacePair::LEVELS);
