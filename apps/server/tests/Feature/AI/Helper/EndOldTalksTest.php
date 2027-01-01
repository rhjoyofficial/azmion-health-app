<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\AI\DataRights\ChatsSection;
use App\Modules\AI\Jobs\EndOldTalksJob;
use App\Modules\Support\Models\Complaint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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
    HelperScene::grownOld($this->scene->talkId, '400 days');
    $job = old21_run();

    expect($job->gone)->toBe(1)->and(DB::table('ai_chat_sessions')->count())->toBe(0)->and(DB::table('ai_chat_messages')->count())->toBe(0)
        ->and((array) DB::table('deletion_logs')->sole(['data_type', 'record_id', 'person_id', 'rule_key', 'rule_value']))
        ->toBe(['data_type' => 'ai_chat_sessions', 'record_id' => $this->scene->talkId, 'person_id' => $this->scene->person->id, 'rule_key' => 'retention.ai_chat.days', 'rule_value' => '365']);
});

it('keeps a talk that is not old enough, a danger, a legal hold and an open complaint', function (string $since, bool $isDanger, ?Closure $hold): void {
    $this->scene->say($isDanger ? HelperScene::DANGER : 'Can I stop taking my tablets?');
    HelperScene::grownOld($this->scene->talkId, $since);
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
    HelperScene::grownOld($this->scene->talkId, '6 years');

    expect(old21_run()->gone)->toBe(1)->and(DB::table('deletion_logs')->value('rule_key'))->toBe('retention.ai_chat_danger.years');
});

it('leaves the case of the doctor whole when the talk goes', function (): void {
    QueueFixtures::shift(RosterFixtures::doctor(['DUT'], 'Farhana Haque'));
    $this->scene->say('Can I stop taking my tablets?');
    $line = DB::table('ai_chat_messages')->where('role', 'user')->value('id');
    $chatId = $this->scene->call('POST', "talks/{$this->scene->talkId}/send", ['lines' => [$line]])->assertCreated()->json('id');
    HelperScene::grownOld($this->scene->talkId, '400 days');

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

/** A caregiver writes about the person of the scene; the talk is old. @return array{0: User, 1: string} the writer and the talk */
function old21_ofCaregiver(HelperScene $scene): array
{
    $writer = BookingFixtures::caregiver($scene->person, ['act_for']);
    $talk = $scene->open($writer);
    $scene->call('POST', "talks/{$talk}/messages", ['text' => 'Which dose would be right?', 'clientKey' => (string) Str::uuid7()], $writer)->assertCreated();
    HelperScene::grownOld($talk, '400 days');

    return [$writer, $talk];
}

it('keeps what a carer wrote about somebody else while the carer is under a legal hold or complains', function (Closure $hold): void {
    [$writer, $talk] = old21_ofCaregiver($this->scene);
    $hold->call($this, $writer);

    expect(old21_run()->gone)->toBe(0)->and(DB::table('ai_chat_messages')->where('session_id', $talk)->count())->toBeGreaterThan(0);
})->with([
    'a legal hold on the writer' => [function (User $writer): void {
        LegalHold::factory()->create(['person_id' => Person::query()->where('user_id', $writer->id)->value('id')]);
    }],
    'a complaint of the writer, about themself' => [function (User $writer): void {
        Complaint::factory()->create(['person_id' => Person::query()->where('user_id', $writer->id)->value('id'), 'raised_by' => $writer->id, 'status' => 'open']);
    }],
    'a complaint of the writer that names nobody' => [function (User $writer): void {
        Complaint::factory()->create(['person_id' => null, 'raised_by' => $writer->id, 'status' => 'open']);
    }],
]);

it('lets the talk go when the hold and the complaint have ended', function (): void {
    [$writer] = old21_ofCaregiver($this->scene);
    LegalHold::factory()->create(['person_id' => Person::query()->where('user_id', $writer->id)->value('id'), 'released_at' => now(), 'released_by' => $writer->id, 'release_reason' => 'The case in court has ended.']);
    Complaint::factory()->closed()->create(['person_id' => $this->scene->person->id, 'raised_by' => $writer->id]);

    expect(old21_run()->gone)->toBe(1);
});

it('deletes nothing when an account is deleted, of the person or of the writer: the night does it, and asks about the other one', function (string $erased): void {
    [$writer, $talk] = old21_ofCaregiver($this->scene);
    $of = Person::query()->where('user_id', $writer->id)->sole();
    [$gone, $held] = $erased === 'person' ? [$this->scene->person, $of] : [$of, $this->scene->person];
    LegalHold::factory()->create(['person_id' => $held->id]);
    app(ChatsSection::class)->erase($gone->id, new ErasureContext(new ErasureRun('data_rights', 'data_rights.deletion_request', 'request-id', (string) Str::uuid7(), $gone->id), $gone->id, $gone->user_id));
    DB::table('persons')->where('id', $gone->id)->update(['erased_at' => now()]);

    expect(old21_run()->gone)->toBe(0)->and(DB::table('ai_chat_sessions')->where('id', $talk)->count())->toBe(1);
    LegalHold::query()->update(['released_at' => now(), 'released_by' => $writer->id, 'release_reason' => 'The case in court has ended.']);
    expect(old21_run()->gone)->toBe(1);
})->with(['person', 'writer']);

it('has one door through which a talk goes, and one that asks for it', function (): void {
    $names = [];
    foreach (File::allFiles(app_path()) as $file) {
        if ($file->getExtension() === 'php' && (str_contains($file->getContents(), 'dorodi.ai_chat_retention') || preg_match('~(AiChatSession|AiChatMessage)::[^;]*->(delete|forceDelete)\(~', $file->getContents()) === 1)) {
            $names[] = $file->getFilename();
        }
    }

    expect($names)->toBe(['EndOldTalksJob.php']);
});

it('keeps the health record of its person as long as the talk is there, and no longer', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    $person = $this->scene->person;
    $entry = PersonAllergy::factory()->create(['person_id' => $person->id]);
    HelperScene::grownOld($this->scene->talkId, '9 years');
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('persons')->where('id', $person->id)->update(['birth_date' => '1980-01-01', 'created_at' => now()->subYears(9)]);
    DB::table('person_allergies')->where('id', $entry->id)->update(['created_at' => now()->subYears(9)]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    $isOver = function () use ($person): bool {
        app()->forgetScopedInstances();

        return app(HealthRecordYears::class)->isOver($person->id);
    };

    expect($isOver())->toBeFalse();
    old21_run();
    expect(DB::table('ai_chat_sessions')->count())->toBe(0)->and($isOver())->toBeTrue();
});
