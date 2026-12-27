<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\BesideTheChange;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\Pot;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\InvitationTexts;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
