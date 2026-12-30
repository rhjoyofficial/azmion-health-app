<?php

declare(strict_types=1);

use App\Core\Notify\MessageAbout;
use App\Core\Time\TestClock;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Actions\Chat\AnswerThread;
use App\Modules\Support\Actions\Chat\CloseThread;
use App\Modules\Support\Actions\Chat\WriteMessage;
use App\Modules\Support\Actions\Tasks\OpenSupportTask;
use App\Modules\Support\Actions\Tasks\TakeTask;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\StaffAlarm;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RacePair;
use Tests\Support\SupportFixtures;

/*
 * The races of the chat, the work list and the night alarm (plan-WP-15, N9, N10 and N14), two connections that commit; and the one that
 * matters most: a danger word that arrives while somebody of ours says "I have seen it".
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->patient, $this->office, $this->colleague] = $this->pair->committed(function (): array {
        (new NotificationTemplateSeeder)->run();
        SupportFixtures::dangerList();

        return [SupportFixtures::patient(), SupportFixtures::staff(), SupportFixtures::staff(['OPS'], 'Karim Office')];
    });
});

afterEach(function (): void {
    // Tables without an id of their own, which down() does not find.
    $this->pair->committed(function (): void {
        DB::table('sms_day_pots')->delete();
        DB::table('notice_keys')->delete();
        DB::table('alarm_phones')->delete();
    });
    $this->pair->down();
});

function wp15bRaceSays(string $words): bool
{
    return app(WriteMessage::class)->handle(test()->patient, $words);
}

function wp15bRaceChat(): SupportThread
{
    $chat = test()->pair->on(fn (): SupportThread => SupportThread::query()->where('user_id', test()->patient->id)->sole());

    // Each side of a race asks on its own connection, also when it is handed this row.
    return $chat->setConnection(null);
}

it('makes one conversation of two first messages at once, with both in it (N10)', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn (): bool => wp15bRaceSays('My first'), fn (): bool => wp15bRaceSays('My second'));

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and($this->pair->on(fn (): int => wp15bRaceChat()->messages()->count()))->toBe(2);
})->with(RacePair::LEVELS);

it('gives a task to one of two who take it at once (N9)', function (string $level): void {
    $task = $this->pair->committed(fn (): string => app(OpenSupportTask::class)->for(TaskKind::CallBack, new MessageAbout('support_thread', $this->patient->id), null, $this->clock->now(), $this->patient->id));
    $answer = $this->pair->raceThenAgain($level, fn () => app(TakeTask::class)->handle($this->office, $task), fn () => app(TakeTask::class)->handle($this->colleague, $task));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'task_taken'])
        ->and($this->pair->on(fn (): ?string => SupportTask::query()->whereKey($task)->value('assigned_to')))->toBe($this->office->id);
})->with(RacePair::LEVELS);

it('rings one round for two danger words at once (N14)', function (string $level): void {
    $this->pair->committed(function (): void {
        SupportFixtures::wakes(2);
        wp15bRaceSays('chest pain');
    });
    $answer = $this->pair->raceThenAgain($level, fn (): bool => app(StaffAlarm::class)->ring(), fn (): bool => app(StaffAlarm::class)->ring());

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and($this->pair->on(fn (): int => DB::table('message_logs')->where('template_key', StaffAlarm::TEXT)->count()))->toBe(2);
})->with(RacePair::LEVELS);

it('never counts a danger word as seen that arrives in the same moment', function (string $level, string $way): void {
    $this->pair->committed(fn (): bool => wp15bRaceSays('chest pain'));
    $chat = wp15bRaceChat();
    $shown = SeeAlarm::stateOf($chat);
    $this->clock->advance('1 minute');
    $answer = $this->pair->raceThenAgain($level, fn (): bool => wp15bRaceSays('now short of breath too'), fn () => $way === 'seen'
        ? app(SeeAlarm::class)->handle($this->office, $chat, $shown)
        : app(AnswerThread::class)->handle($this->office, $chat->id, 'We call you', $shown));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'new_danger'])->and(wp15bRaceChat()->urgent_seen_at)->toBeNull();
})->with(RacePair::LEVELS)->with(['seen', 'an answer']);

it('does not close a conversation while a danger word arrives in it', function (string $level): void {
    $this->pair->committed(fn (): bool => wp15bRaceSays('I cannot find my receipt'));
    $chat = wp15bRaceChat();
    $answer = $this->pair->raceThenAgain($level, fn (): bool => wp15bRaceSays('chest pain'), fn () => app(CloseThread::class)->handle($this->office, $chat->id));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'see_first'])->and(wp15bRaceChat()->status)->toBe('open');
})->with(RacePair::LEVELS);
