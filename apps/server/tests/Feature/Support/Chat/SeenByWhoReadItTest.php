<?php

declare(strict_types=1);

use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Jobs\AlarmClockJob;
use App\Modules\Support\Jobs\CloseQuietThreadsJob;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Models\SupportMessage;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;
use Tests\Support\MessageFixtures;
use Tests\Support\SupportFixtures;

/*
 * Only somebody who had the danger word before their eyes stops the alarm (plan-WP-15 decisions 22 and 34). What the page showed goes
 * back with "I have seen it" and with the answer; a newer one is not seen. And no way ends a conversation with an unseen one.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->office = SupportFixtures::staff();
});

function wp15bSays(string $words): void
{
    test()->clock->advance('1 minute');
    SupportFixtures::post(test()->patient, '/app/support/messages', ['body' => $words])->assertSessionHasNoErrors();
}

it('does not count a danger word as seen that came after the page was opened', function (string $door): void {
    wp15bSays('chest pain');
    $chat = SupportFixtures::chatOf($this->patient);
    $shown = SupportFixtures::shown($this->office, $chat);
    wp15bSays('now short of breath too');
    $this->clock->advance('15 minutes');
    AlarmClockJob::dispatchSync();
    $lines = SupportMessage::query()->count();

    $url = "/admin/support/threads/{$chat->id}/{$door}";
    SupportFixtures::post($this->office, $url, ['body' => 'We call you', 'urgent_at' => $shown])->assertSessionHasErrors('form');
    expect($chat->refresh()->urgent_seen_at)->toBeNull()
        ->and($chat->status)->toBe('open')
        ->and(SupportFixtures::task('danger_message')->status)->toBe('open')
        ->and(SupportMessage::query()->count())->toBe($lines)
        ->and(DB::table('audit_logs')->where('action', 'support.alarm_seen')->count())->toBe(0);

    // The page has loaded the case again: now it was read.
    SupportFixtures::post($this->office, $url, ['body' => 'We call you', 'urgent_at' => SupportFixtures::shown($this->office, $chat)])->assertSessionHasNoErrors();
    expect($chat->refresh()->urgent_seen_by)->toBe($this->office->id)->and(SupportFixtures::task('danger_message')->status)->toBe('done');
})->with(['seen', 'messages']);

it('counts nothing as seen when the page showed no danger word', function (?string $shown): void {
    wp15bSays('I cannot find my receipt');
    $chat = SupportFixtures::chatOf($this->patient);
    expect(SupportFixtures::shown($this->office, $chat))->toBeNull();
    wp15bSays('chest pain');

    foreach (['seen', 'messages'] as $door) {
        SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/{$door}", ['body' => 'It is on your page', 'urgent_at' => $shown])->assertSessionHasErrors();
    }
    expect($chat->refresh()->urgent_seen_at)->toBeNull()->and(SupportMessage::query()->where('sender_side', 'staff')->count())->toBe(0);
})->with(['nothing' => [null], 'some words' => ['yes'], 'a time before it' => ['2027-01-15T06:00:00.000000Z']]);

it('answers a program with 409', function (): void {
    wp15bSays('chest pain');
    SupportFixtures::in($this->office);

    test()->postJson('/admin/support/threads/'.SupportFixtures::chatOf($this->patient)->id.'/seen')->assertStatus(409)->assertJson(['code' => 'new_danger']);
});

it('shows the danger word only on the page where it stands, and leads there from every other one', function (): void {
    wp15bSays('chest pain');
    $chat = SupportFixtures::chatOf($this->patient);
    foreach (range(1, 55) as $line) {
        // Slowly enough for the limiter of 20 in an hour.
        $this->clock->advance('3 minutes');
        wp15bSays("line {$line}");
    }
    $url = "/admin/support/threads/{$chat->id}";
    $newest = SupportFixtures::page($this->office, $url)['thread'];
    expect([$newest['isUrgent'], $newest['urgentAt']])->toBe([true, null])->and($newest['urgentBefore'])->not->toBeNull();

    $there = SupportFixtures::page($this->office, "{$url}?before={$newest['urgentBefore']}")['thread'];
    expect(array_column($there['lines'], 'body'))->toBe(['chest pain'])->and($there['urgentAt'])->not->toBeNull();

    wp15bSays('short of breath');
    // It is on the newest page now, and not on this older one.
    $older = SupportFixtures::page($this->office, "{$url}?before={$newest['urgentBefore']}")['thread'];
    expect([$older['urgentAt'], $older['urgentBefore'], $older['isUrgent']])->toBe([null, null, true])
        ->and(SupportFixtures::shown($this->office, $chat))->not->toBeNull();
});

it('asks the same of a complaint and of the contact page', function (string $model): void {
    $case = $model::factory()->create(['urgent_at' => $this->clock->now()]);
    $first = SeeAlarm::stateOf($case->refresh());
    $this->clock->advance('1 minute');
    $case->update(['urgent_at' => $this->clock->now()]);

    expect(fn () => app(SeeAlarm::class)->handle($this->office, $case, $first))->toThrow(SupportProblem::class, 'new_danger');
    expect($case->refresh()->urgent_seen_at)->toBeNull();

    app(SeeAlarm::class)->handle($this->office, $case, SeeAlarm::stateOf($case));
    expect($case->refresh()->urgent_seen_by)->toBe($this->office->id);
})->with([[Complaint::class], [ContactMessage::class]]);

it('never closes a conversation with an unseen danger word by itself', function (): void {
    MessageFixtures::setting('support.auto_close_days', 7);
    wp15bSays('chest pain');
    $chat = SupportFixtures::chatOf($this->patient);
    $chat->update(['status' => 'waiting_user', 'last_side' => 'staff']);
    $this->clock->advance('8 days');
    CloseQuietThreadsJob::dispatchSync();
    expect($chat->refresh()->status)->toBe('waiting_user');

    SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/seen", ['urgent_at' => SupportFixtures::shown($this->office, $chat)])->assertSessionHasNoErrors();
    CloseQuietThreadsJob::dispatchSync();
    expect($chat->refresh()->status)->toBe('closed');
});

it('does not end a call-back while its note holds an unseen danger word, and writes nothing of the task', function (): void {
    SupportFixtures::post($this->patient, '/app/support/call-backs', ['at' => '2027-01-15T06:30:00Z', 'note' => 'chest pain'])->assertSessionHasNoErrors();
    $task = SupportFixtures::task('call_back');
    $chat = SupportFixtures::chatOf($this->patient, 'call_back');
    $before = $task->getRawOriginal();

    SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/outcome", ['reached' => true, 'note' => 'Called'])->assertSessionHasErrors('form');
    expect($task->refresh()->getRawOriginal())->toBe($before)->and($chat->refresh()->status)->toBe('open')
        ->and(DB::table('audit_logs')->where('action', 'support.task_outcome')->count())->toBe(0);

    SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/seen", ['urgent_at' => SupportFixtures::shown($this->office, $chat)])->assertSessionHasNoErrors();
    SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/outcome", ['reached' => true, 'note' => 'Called'])->assertSessionHasNoErrors();
    expect([$task->refresh()->status, $chat->refresh()->status])->toBe(['done', 'closed']);
});
