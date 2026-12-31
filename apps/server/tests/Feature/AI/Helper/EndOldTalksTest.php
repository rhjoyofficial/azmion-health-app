<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\AI\DataRights\ChatsSection;
use App\Modules\AI\Jobs\EndOldTalksJob;
use App\Modules\Support\Models\Complaint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperScene;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * How long a talk with the helper stays (plan-WP-21 decision 24 and "Data"): it closes when it goes quiet, it goes when its time is over, a danger
 * stays longer, a legal hold and an open complaint keep it, and what a doctor got stays whole. The copy of the data gives the words to their writer alone.
 */

beforeEach(function (): void {
    $this->scene = HelperScene::signedUp();
    $this->scene->open();
});

/** Makes the talk old: closed, and quiet for so long. */
function old21_talk(string $talkId, string $since): void
{
    DB::table('ai_chat_sessions')->where('id', $talkId)->update(['started_at' => DB::raw("now() - interval '{$since}' - interval '1 hour'"), 'last_message_at' => DB::raw("now() - interval '{$since}'"),
        'closed_at' => DB::raw("now() - interval '{$since}'")]);
}

function old21_run(): EndOldTalksJob
{
    $job = new EndOldTalksJob;
    app()->call($job->handle(...));

    return $job;
}

it('closes a talk that went quiet, stops its open tasks, and deletes nothing of it', function (): void {
    $this->scene->say(HelperScene::ASKED);
    DB::table('ai_chat_sessions')->update(['started_at' => now()->subHours(30), 'last_message_at' => now()->subHours(25)]);
    $job = old21_run();

    expect([$job->closed, $job->gone])->toBe([1, 0])->and(DB::table('ai_chat_sessions')->whereNull('closed_at')->count())->toBe(0)
        ->and(DB::table('ai_jobs')->whereIn('status', ['queued', 'running'])->count())->toBe(0)->and(HelperScene::stored())->toBeGreaterThan(0);
});

it('deletes a talk after its time and says so in the deletion log, without a word of it', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    old21_talk($this->scene->talkId, '400 days');
    $job = old21_run();

    expect($job->gone)->toBe(1)->and(DB::table('ai_chat_sessions')->count())->toBe(0)->and(DB::table('ai_chat_messages')->count())->toBe(0)
        ->and((array) DB::table('deletion_logs')->sole(['data_type', 'record_id', 'person_id', 'rule_key', 'rule_value']))
        ->toBe(['data_type' => 'ai_chat_sessions', 'record_id' => $this->scene->talkId, 'person_id' => $this->scene->person->id, 'rule_key' => 'retention.ai_chat.days', 'rule_value' => '365']);
});

it('keeps a talk that is not old enough, a danger, a legal hold and an open complaint', function (string $since, bool $isDanger, ?Closure $hold): void {
    $this->scene->say($isDanger ? HelperScene::DANGER : 'Can I stop taking my tablets?');
    old21_talk($this->scene->talkId, $since);
    $hold?->call($this);

    expect(old21_run()->gone)->toBe(0)->and(DB::table('ai_chat_sessions')->count())->toBe(1);
})->with([
    'not old enough' => ['300 days', false, null],
    'a danger' => ['400 days', true, null],
    'a hold on the talk' => ['400 days', false, function (): void {
        DB::table('ai_chat_sessions')->update(['legal_hold_until' => now()->addYear()]);
    }],
    'a legal hold on the person' => ['400 days', false, function (): void {
        LegalHold::factory()->create(['person_id' => $this->scene->person->id]);
    }],
    'an open complaint' => ['400 days', false, function (): void {
        Complaint::factory()->create(['person_id' => $this->scene->person->id, 'raised_by' => $this->scene->user->id, 'status' => 'open']);
    }],
]);

it('deletes a danger after its longer time', function (): void {
    $this->scene->say(HelperScene::DANGER);
    old21_talk($this->scene->talkId, '6 years');

    expect(old21_run()->gone)->toBe(1)->and(DB::table('deletion_logs')->value('rule_key'))->toBe('retention.ai_chat_danger.years');
});

it('leaves the case of the doctor whole when the talk goes', function (): void {
    QueueFixtures::shift(RosterFixtures::doctor(['DUT'], 'Farhana Haque'));
    $this->scene->say('Can I stop taking my tablets?');
    $line = DB::table('ai_chat_messages')->where('role', 'user')->value('id');
    $chatId = $this->scene->call('POST', "talks/{$this->scene->talkId}/send", ['lines' => [$line]])->assertCreated()->json('id');
    old21_talk($this->scene->talkId, '400 days');

    expect(old21_run()->gone)->toBe(1)->and(DB::table('doctor_chats')->where('id', $chatId)->sole()->ai_chat_session_id)->toBeNull()
        ->and(DB::table('doctor_chat_messages')->where('chat_id', $chatId)->count())->toBe(2);
});

it('gives the words of a talk to their writer, and of the talk of another one only that it is there', function (): void {
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for']);
    $this->scene->say('Can I stop taking my tablets?');
    $own = $this->scene->talkId;
    $theirs = $this->scene->open($acts);
    $this->scene->call('POST', "talks/{$theirs}/messages", ['text' => 'Which dose would be right?', 'clientKey' => (string) Str::uuid7()], $acts)->assertCreated();
    app()->forgetScopedInstances();
    $bundle = new ExportBundle;
    app(ChatsSection::class)->export($this->scene->person->id, $bundle);
    $copy = (string) json_encode($bundle->sections()['ai.chats']);

    expect($own)->not->toBe($theirs)->and($copy)->toContain('Can I stop taking my tablets?')->toContain('helper_talk_of_others')->not->toContain('Which dose');
});
