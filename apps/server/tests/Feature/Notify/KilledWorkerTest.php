<?php

declare(strict_types=1);

use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\MessageDelivery;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsAnswer;
use App\Modules\Accounts\Jobs\NoteOwnerWarnedJob;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Jobs\SendDeletionNoticeJob;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\FlowsFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;

/*
 * F3 (plan-WP-15 decision 2): a worker may die at every point. Never two SMS of an ordinary message, at most two of a ring, a
 * dangerous value and the night alarm, and no row stays open for ever.
 *
 * "Dies" = the steps of MessageDelivery are called one by one and the rest is never called.
 */

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    $this->user = MessageFixtures::login();
    $this->delivery = app(MessageDelivery::class);
});

/** Runs the job of every minute for a quarter of an hour. */
function killedWait(object $clock): void
{
    foreach (range(1, 15) as $_) {
        $clock->advance('PT1M');
        MessageFixtures::minute();
    }
}

const KILLED_POTS = ['normal' => [Pot::Normal], 'urgent' => [Pot::Urgent], 'critical' => [Pot::Critical], 'night alarm' => [Pot::NightAlarm]];

it('sends the message once when the job was lost before anybody took it', function (Pot $pot): void {
    $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user, $pot));
    MessageFixtures::minute();
    // The job of this second may still be on its way: it is left alone for a minute.
    expect(MessageFixtures::row($id)->status)->toBe('queued');

    killedWait($this->clock);

    expect($this->sms->numbers())->toBe([MessageFixtures::NUMBER])->and(MessageFixtures::row($id)->status)->toBe('sent');
})->with(KILLED_POTS);

it('does not know whether an ordinary message went out when the worker died after taking it, and never sends it again', function (): void {
    $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user));
    expect($this->delivery->take($id))->not->toBeNull()->and(MessageFixtures::row($id)->status)->toBe('sending');

    killedWait($this->clock);

    expect($this->sms->handed)->toBe([])
        ->and($this->sms->asked)->toBe([$id])
        ->and(MessageFixtures::row($id)->status)->toBe('unknown');
});

it('sends the other three once more after 45 seconds, and only once', function (Pot $pot): void {
    $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user, $pot));
    $this->delivery->take($id);

    $this->clock->advance('PT44S');
    MessageFixtures::lookAfter($id);
    expect($this->sms->handed)->toBe([])->and(MessageFixtures::row($id)->status)->toBe('sending');

    $this->clock->advance('PT1S');
    MessageFixtures::lookAfter($id);
    expect($this->sms->handed)->toHaveCount(1)
        ->and(MessageFixtures::row($id)->status)->toBe('sent')
        ->and(MessageFixtures::row($id)->again_after_unknown)->toBe(1);

    killedWait($this->clock);
    expect($this->sms->handed)->toHaveCount(1);
})->with(array_slice(KILLED_POTS, 1));

it('never sends an ordinary message twice when the worker died after sending it', function (): void {
    $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user));
    $taken = $this->delivery->take($id);
    $this->delivery->send($taken);

    killedWait($this->clock);
    SendMessage::dispatchSync($id);

    expect($this->sms->handed)->toHaveCount(1)->and(MessageFixtures::row($id)->status)->toBe('unknown');
});

it('sends the other three twice at most when every worker dies after sending', function (Pot $pot): void {
    $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user, $pot));
    $this->delivery->send($this->delivery->take($id));
    $this->clock->advance('PT45S');
    // The service cannot tell, so it is tried once more; this worker dies as well.
    $again = $this->delivery->take($id, again: true);
    expect($again)->toBeNull();
    $this->delivery->giveUp($id);
    $again = $this->delivery->take($id, again: true);
    $this->delivery->send($again);

    killedWait($this->clock);
    MessageFixtures::lookAfter($id);

    expect($this->sms->handed)->toHaveCount(2)
        ->and(MessageFixtures::row($id)->status)->toBe('unknown')
        ->and($this->delivery->take($id, again: true))->toBeNull();
})->with(array_slice(KILLED_POTS, 1));

it('asks the service by our own number first, and believes it', function (Pot $pot, SmsAnswer $answer, string $status): void {
    $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user, $pot));
    $this->delivery->send($this->delivery->take($id));
    $this->sms->knows($id, $answer);

    $this->clock->advance('PT2M');
    MessageFixtures::minute();

    expect($this->sms->handed)->toHaveCount(1)
        ->and(MessageFixtures::row($id)->status)->toBe($status);
})->with([
    'ordinary, it has it' => [Pot::Normal, SmsAnswer::accepted('T-1'), 'sent'],
    'urgent, it has it' => [Pot::Urgent, SmsAnswer::accepted('T-1'), 'sent'],
    // A clear "no" is a clear "no", also when it comes late: the row is tried again as after every "no".
    'ordinary, it refused it' => [Pot::Normal, SmsAnswer::refused('no_credit'), 'waiting'],
    'urgent, it refused it' => [Pot::Urgent, SmsAnswer::refused('no_credit'), 'waiting'],
]);

it('does nothing when the worker died after writing the answer', function (Pot $pot): void {
    $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user, $pot));
    $taken = $this->delivery->take($id);
    $this->delivery->write($taken, $this->delivery->send($taken));

    killedWait($this->clock);
    SendMessage::dispatchSync($id);
    MessageFixtures::lookAfter($id);

    expect($this->sms->handed)->toHaveCount(1)->and(MessageFixtures::row($id)->status)->toBe('sent');
})->with(KILLED_POTS);

it('writes a late answer, also when nobody knew any more', function (): void {
    $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user));
    $taken = $this->delivery->take($id);
    $answer = $this->delivery->send($taken);
    $this->clock->advance('PT2M');
    MessageFixtures::minute();
    expect(MessageFixtures::row($id)->status)->toBe('unknown');

    $this->delivery->write($taken, $answer);

    expect(MessageFixtures::row($id))->status->toBe('sent')->provider_ref->toBe('T-1');
});

it('rings inside its two minutes: the second try leaves with the real 45 seconds, also after a clear no', function (bool $dies): void {
    $rings = $this->clock->now();
    $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user, Pot::Urgent, validUntil: $rings->addMinutes(2)));
    $this->clock->advance('PT30S');
    if ($dies) {
        $this->delivery->take($id);
        $this->clock->advance('PT45S');
        MessageFixtures::lookAfter($id);
    } else {
        $this->sms->says(SmsAnswer::refused('no_connection'), SmsAnswer::accepted('T-2'));
        SendMessage::dispatchSync($id);
        expect(MessageFixtures::row($id)->status)->toBe('waiting');
        $this->clock->advance('PT30S');
        SendMessage::dispatchSync($id);
    }

    expect(MessageFixtures::row($id)->status)->toBe('sent')
        ->and($this->clock->now()->lessThan($rings->addMinutes(2)))->toBeTrue();
})->with(['the worker dies' => [true], 'the service says no' => [false]]);

/** The process ends at the first write that names this column. */
function killedAtWriteOf(string $column): void
{
    $dies = true;
    DB::connection()->beforeExecuting(function (string $query) use ($column, &$dies): void {
        if ($dies && str_starts_with(strtolower($query), 'update') && str_contains($query, $column)) {
            $dies = false;

            throw new RuntimeException('the worker died');
        }
    });
}

describe('a step that waits for "sent"', function (): void {
    beforeEach(function (): void {
        $this->clock = AccessFixtures::boot();
        $this->sms = FakeSmsGateway::bind();
    });

    it('finds the last notice of a deletion that left before the worker died, and sends no second one', function (): void {
        [$user, $person] = PeopleFixtures::patient();
        $request = DeletionFixtures::off($person);
        $this->clock->advance('54 days');
        $sentAt = $this->clock->now();
        killedAtWriteOf('last_notice_at');
        $run = fn () => app()->call([new SendDeletionNoticeJob($request->id), 'handle']);
        expect($run)->toThrow(RuntimeException::class, 'the worker died');
        expect($this->sms->handed)->toHaveCount(1)->and($request->refresh()->last_notice_at)->toBeNull();

        // The queue hands the job to another worker, or the run of the next hour does.
        $this->clock->advance('PT1H');
        $run();

        expect($this->sms->handed)->toHaveCount(1)
            ->and($request->refresh()->last_notice_at?->equalTo($sentAt))->toBeTrue()
            ->and($request->last_notice_to)->toBe([$user->id]);
    });

    it('finds the warning about a number move that left before the worker died, and the wait counts from it', function (string $how): void {
        [$user] = PeopleFixtures::patient();
        $sentAt = $this->clock->now();
        $job = new OpenSupportNumberMoveJob(PhoneChangeEvidence::factory()->create()->id, $user->id, (string) $user->phone_enc, FlowsFixtures::phone(), true, true);
        killedAtWriteOf('owner_warned_at');
        expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'the worker died');
        $move = PhoneChangeRequest::query()->where('user_id', $user->id)->sole();
        expect($this->sms->handed)->toHaveCount(1)->and($move->owner_warned_at)->toBeNull();

        $this->clock->advance('PT5M');
        $how === 'the job runs again' ? app()->call([$job, 'handle']) : NoteOwnerWarnedJob::dispatchSync();

        expect($this->sms->handed)->toHaveCount(1)->and($move->refresh()->owner_warned_at?->equalTo($sentAt))->toBeTrue();
    })->with(['the job runs again', 'the job is lost, and the look of every five minutes finds it']);
});
