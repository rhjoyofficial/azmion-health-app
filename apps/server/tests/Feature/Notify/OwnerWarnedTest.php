<?php

declare(strict_types=1);

use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsGateway;
use App\Modules\Accounts\Actions\Moves\ObjectToNumberMove;
use App\Modules\Accounts\Jobs\NoteOwnerWarnedJob;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\FlowsFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;

/*
 * The warning to the old number of a move (plan-WP-15 decision 1, plan-WP-08 decision 37): the 24 hours before an approval count
 * from the moment a service took the text, and from nothing else.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    [$this->user] = PeopleFixtures::patient();
    $this->old = (string) $this->user->phone_enc;
    $this->sms = FakeSmsGateway::bind();
    $this->job = new OpenSupportNumberMoveJob(PhoneChangeEvidence::factory()->create()->id, $this->user->id, $this->old, FlowsFixtures::phone(), true, true);
});

function ownerMove(): PhoneChangeRequest
{
    return PhoneChangeRequest::query()->where('user_id', test()->user->id)->sole();
}

function ownerRun(): void
{
    app()->call([test()->job, 'handle']);
}

/** The jobs of every minute and of every five minutes, for a quarter of an hour. */
function ownerWait(): void
{
    foreach (range(1, 15) as $minute) {
        test()->clock->advance('1 minute');
        MessageFixtures::minute();
        if ($minute % 5 === 0) {
            NoteOwnerWarnedJob::dispatchSync();
        }
    }
}

it('starts no wait while nobody knows that the text went out', function (SmsAnswer $answer, string $status): void {
    $this->sms->says($answer);
    ownerRun();
    ownerWait();

    expect(MessageLog::query()->where('template_key', 'accounts.phone_move_requested')->sole()->status)->toBe($status)
        ->and(ownerMove()->owner_warned_at)->toBeNull();
})->with(['a clear no' => [SmsAnswer::refused('wrong_number'), 'failed'], 'silence' => [SmsAnswer::unknown(), 'unknown']]);

it('starts the wait with the try that a service took', function (SmsAnswer $first): void {
    $this->sms->says($first, SmsAnswer::accepted('T-2'));
    $start = $this->clock->now();
    ownerRun();
    expect(ownerMove()->owner_warned_at)->toBeNull();
    ownerWait();

    $text = MessageLog::query()->where('template_key', 'accounts.phone_move_requested')->sole();
    expect($text->status)->toBe('sent')->and($text->sent_at?->greaterThan($start))->toBeTrue()
        ->and(ownerMove()->owner_warned_at?->equalTo($text->sent_at))->toBeTrue()
        ->and($this->sms->numbers())->toBe([$this->old, $this->old]);
})->with(['after a clear no' => [SmsAnswer::refused('no_credit')], 'after "later"' => [SmsAnswer::later(5)], 'after silence' => [SmsAnswer::unknown()]]);

it('writes no second text while the first is on its way, also when staff press the button', function (): void {
    $this->sms->says(SmsAnswer::refused('no_credit'), SmsAnswer::accepted('T-2'));
    ownerRun();
    ownerRun();
    AccessFixtures::signIn($this->checker);

    $this->postJson('/admin/phone-moves/'.ownerMove()->id.'/warn')->assertStatus(409)->assertJsonPath('code', 'phone_move_text_on_its_way');
    ownerWait();

    expect(MessageLog::query()->where('template_key', 'accounts.phone_move_requested')->count())->toBe(1)
        ->and(ownerMove()->owner_warned_at)->not->toBeNull();
});

it('lets staff send it again once it has ended without arriving', function (): void {
    $this->sms->says(SmsAnswer::refused('wrong_number'));
    ownerRun();
    ownerWait();
    $this->sms->says(SmsAnswer::accepted('T-9'));
    AccessFixtures::signIn($this->checker);

    $this->postJson('/admin/phone-moves/'.ownerMove()->id.'/warn')->assertStatus(303);

    expect(ownerMove()->owner_warned_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and(AccessFixtures::audits('phone_move.warning_asked'))->toHaveCount(1);
});

/** The secret of the link in a text. */
function ownerLink(string $body): string
{
    return preg_match('~/phone-move/object/([A-Za-z0-9_-]{43})~', $body, $found) === 1 ? $found[1] : throw new LogicException('no link in the text');
}

// No limit stands here: the warning goes in any case (NoticeRules::goesInAnyCase), so no limit can end it.
it('writes a second warning when the job runs again after the first ended without being handed over', function (Closure $first, string $ended): void {
    $first();
    $this->sms->says(SmsAnswer::accepted('T-9'));
    ownerRun();

    expect(MessageLog::query()->where('template_key', 'accounts.phone_move_requested')->orderBy('id')->get()->map(fn (MessageLog $row): string => trim("{$row->status} {$row->reason}"))->all())->toBe([$ended, 'sent'])
        ->and(ownerMove()->owner_warned_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and(ownerLink(collect($this->sms->handed)->last()->body))->not->toBeEmpty();
})->with([
    'refused' => [function (): void {
        test()->sms->says(SmsAnswer::refused('wrong_number'));
        ownerRun();
        ownerWait();
    }, 'failed wrong_number'],
    'silence until the end' => [function (): void {
        test()->sms->says(SmsAnswer::unknown());
        ownerRun();
        ownerWait();
    }, 'unknown'],
    'too late: no worker for more than a day' => [function (): void {
        Queue::fakeFor(fn () => ownerRun(), [SendMessage::class]);
        test()->clock->advance('25 hours');
        MessageFixtures::minute();
    }, 'skipped too_late'],
]);

// Silence can mean that the first text arrived after all, so its link stays good beside the new one.
it('gives the second warning a link of its own; either one stops the move, and then there is nothing left for the other', function (int $pressed): void {
    $this->sms->says(SmsAnswer::unknown());
    ownerRun();
    ownerWait();
    $this->sms->says(SmsAnswer::accepted('T-9'));
    ownerRun();
    $links = array_values(array_unique(array_map(fn (object $text): string => ownerLink($text->body), $this->sms->handed)));
    expect($links)->toHaveCount(2);
    $objections = app(ObjectToNumberMove::class);
    expect(array_map(fn (string $link): string => $objections->linkState($link), $links))->toBe(['confirm', 'confirm']);

    expect($objections->byLink($links[$pressed]))->toBe('done')
        ->and(ownerMove()->status)->toBe('rejected')
        ->and(ownerMove()->objected_at)->not->toBeNull()
        ->and(array_map(fn (string $link): string => $objections->linkState($link), $links))->toBe(['done', 'done'])
        // The other link pressed later: the same answer, and nobody is told a second time.
        ->and($objections->byLink($links[1 - $pressed]))->toBe('done')
        ->and(AccessFixtures::audits('phone_move.objected'))->toHaveCount(1);
})->with(['the first link' => [0], 'the second link' => [1]]);

it('does not send it any more when the move has ended, and marks no ended move', function (): void {
    $this->sms->says(SmsAnswer::refused('no_credit'), SmsAnswer::accepted('T-2'));
    ownerRun();
    DB::table('phone_change_requests')->where('id', ownerMove()->id)->update(['status' => 'rejected', 'new_phone_enc' => null]);
    ownerWait();

    expect(MessageLog::query()->where('template_key', 'accounts.phone_move_requested')->sole())->status->toBe('skipped')->reason->toBe('not_true_any_more')
        ->and(ownerMove()->owner_warned_at)->toBeNull()->and($this->sms->handed)->toHaveCount(1);
});

it('keeps no link that opens something after the text has left', function (): void {
    ownerRun();

    expect($this->sms->handed[0]->body)->toContain('/phone-move/object/')
        ->and(MessageLog::query()->where('template_key', 'accounts.phone_move_requested')->sole()->body_enc)->toBeNull();
});

it('writes nothing without a service', function (): void {
    app()->instance(SmsGateway::class, new NoSmsGateway);
    rescue(fn () => ownerRun(), report: false);

    expect(MessageLog::query()->where('template_key', 'accounts.phone_move_requested')->count())->toBe(0)->and(ownerMove()->owner_warned_at)->toBeNull();
});

it('looks at all of them every five minutes', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => $event->description === NoteOwnerWarnedJob::class);

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('*/5 * * * *');
});
