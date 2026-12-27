<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MissingPlaceholder;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\Outbox;
use App\Core\Notify\Pot;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\Erasure\AccountDeletedText;
use App\Modules\Accounts\Support\InvitationTexts;
use App\Modules\Accounts\Support\PhoneMoveNotices;
use App\Modules\Foundation\Actions\VerifyPin;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffTexts;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RacePair;

/*
 * A text is written in the transaction of what it tells of (plan-WP-15 decision 1), and what it tells of stands whatever is wrong
 * with the text: one wrong word in a template must not take back a lock, a move or a deletion. Only the warning before a number
 * move is needed itself, and fails loudly.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->phone = (string) $this->user->phone_enc;
});

/** The words of $key name a value that nobody gives, in both languages. */
function brokenWords(string $key): void
{
    foreach (NotificationTemplate::query()->where('key', $key)->where('channel', 'sms')->where('status', 'published')->get() as $old) {
        $old->update(['status' => 'retired']);
        NotificationTemplate::query()->create(['version' => $old->version + 1, 'body' => 'Dorodi {{nobody_gives_this}}', 'status' => 'published']
            + $old->only(['key', 'channel', 'locale', 'title', 'edited_by']));
    }
}

/** The database refuses the row of $key: an error that would end the whole transaction. */
function brokenRow(string $key): void
{
    DB::statement("ALTER TABLE message_logs ADD CONSTRAINT broken_row_check CHECK (template_key <> '{$key}') NOT VALID");
}

function brokenMove(bool $returns = false): PhoneChangeRequest
{
    return PhoneChangeRequest::factory()->support()->create(['user_id' => test()->user->id, 'old_phone_hash' => BlindIndex::of(BlindIndex::PHONE, test()->phone), 'returns' => $returns]);
}

/** What writes the text of $key. */
function brokenSend(string $key): void
{
    [$user, $phone, $other] = [test()->user, test()->phone, '+8801911000001'];
    $moves = app(PhoneMoveNotices::class);
    match ($key) {
        'security.phone_changed' => SecurityNotices::sendAfterCommit($user, $key),
        'security.phone_change_not_me' => SecurityNotices::toOldNumber($user, $other, 'https://dorodi.test/freeze/abc'),
        'staff.invite', 'staff.phone_changed_old' => StaffTexts::sendAfterCommit($user, $phone, $key, ['hours' => 24, 'link' => 'https://dorodi.test/admin/sign-in']),
        'accounts.phone_move_decided', 'accounts.phone_move_old_number' => $moves->completedAfterCommit(brokenMove(), $user, $other, $phone, 'https://dorodi.test/freeze/abc'),
        'accounts.phone_return_old_number' => $moves->returnedAfterCommit(brokenMove(true), $user, $other, $phone),
        'accounts.phone_move_refused' => $moves->refusedAfterCommit($other),
        'accounts.account_deleted' => app(AccountDeletedText::class)->sendAfterCommit($phone, 'en'),
        'accounts.invitation_received' => app(InvitationTexts::class)->sendAfterCommit(AccountInvitation::factory()->create()->id, $phone, BlindIndex::of(BlindIndex::PHONE, $phone)),
        'accounts.deletion_accepted' => app(DeletionNotices::class)->accepted(DeletionFixtures::off(test()->person, $user)),
    };
}

function brokenCount(string $key): int
{
    return MessageLog::query()->where('channel', 'sms')->where('template_key', $key)->count();
}

it('lets the change stand and reports the fault', function (string $key, string $fault): void {
    Exceptions::fake();
    $fault === 'words' ? brokenWords($key) : brokenRow($key);

    DB::transaction(function () use ($key): void {
        brokenSend($key);
        // What comes after it in the same transaction is still written.
        User::query()->whereKey(test()->user->id)->update(['locale' => 'en']);
    });

    expect(brokenCount($key))->toBe(0)->and($this->user->refresh()->locale)->toBe('en');
    Exceptions::assertReported($fault === 'words' ? MissingPlaceholder::class : QueryException::class);
})->with([
    'security.phone_changed', 'security.phone_change_not_me', 'staff.invite', 'staff.phone_changed_old',
    'accounts.phone_move_decided', 'accounts.phone_move_old_number', 'accounts.phone_return_old_number', 'accounts.phone_move_refused',
    'accounts.account_deleted', 'accounts.invitation_received', 'accounts.deletion_accepted',
])->with(['words', 'row']);

it('still writes the text to the other number of a move', function (): void {
    Exceptions::fake();
    brokenWords('accounts.phone_move_decided');

    DB::transaction(fn () => brokenSend('accounts.phone_move_decided'));

    expect(brokenCount('accounts.phone_move_old_number'))->toBe(1);
});

it('locks the PIN after the last wrong try, also when its text cannot be written', function (string $fault): void {
    Exceptions::fake();
    $fault === 'words' ? brokenWords('security.pin_locked') : brokenRow('security.pin_locked');

    foreach (range(1, 5) as $_) {
        $this->clock->advance('1 second');
        FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($this->user, '000999'));
    }

    expect(DB::table('users')->where('id', $this->user->id)->value('pin_locked_until'))->not->toBeNull()
        ->and(FactorsFixtures::events($this->user, 'pin_failed'))->toHaveCount(5)
        ->and(FactorsFixtures::events($this->user, 'pin_locked'))->toHaveCount(1)
        ->and(FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($this->user, FactorsFixtures::PIN))?->problem)->toBe('pin_locked')
        ->and(brokenCount('security.pin_locked'))->toBe(0);
    Exceptions::assertReported($fault === 'words' ? MissingPlaceholder::class : QueryException::class);
})->with(['words', 'row']);

it('fails loudly when the owner of a number cannot be warned, and no wait begins', function (bool $returns, string $key): void {
    brokenWords($key);
    $move = brokenMove($returns);

    expect(fn () => app(PhoneMoveNotices::class)->warnOwner($move, $this->phone))->toThrow(MissingPlaceholder::class)
        ->and(brokenCount($key))->toBe(0)->and($move->refresh()->owner_warned_at)->toBeNull()
        ->and(DB::table('auth_tickets')->where('kind', 'move_objection')->count())->toBe(0);
})->with([[false, 'accounts.phone_move_requested'], [true, 'accounts.phone_return_requested']]);

it('hands a deadlock on, so that the whole change runs again', function (): void {
    expect(fn () => DB::transaction(fn (): bool => BesideTheChange::write(fn () => DB::statement("DO $$ BEGIN RAISE EXCEPTION 'could not serialize' USING ERRCODE = '40001'; END $$"))))
        ->toThrow(DeadlockException::class);

    $pair = new RacePair;
    try {
        $runs = 0;
        $written = $pair->on(function () use (&$runs): int {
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

            return DB::table('message_logs')->where('user_id', $user->id)->count();
        });
        expect($runs)->toBe(2)->and($written)->toBe(1);
    } finally {
        $pair->down();
    }
});

it('says whether the text was written', function (): void {
    Exceptions::fake();

    expect(BesideTheChange::write(fn (): null => null))->toBeTrue()
        ->and(BesideTheChange::write(fn () => throw new RuntimeException('no')))->toBeFalse();
    Exceptions::assertReported(RuntimeException::class);
});
