<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Actions\Transcript\HearPiece;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\Calls\Actions\Consent\TakeConsentBack;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AiServiceFake;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CallScene;
use Tests\Support\FakeRecorder;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * What was said in the call (plan-WP-20 decision 14): one task for each sealed piece of sound, and its lines stand once in our database,
 * however often and in whatever order the pieces are told. Who may be listened to is asked by the way to the sound (WP-16b) and by us.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    $this->ai = VisitAiFixtures::service();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->booking = VisitAiFixtures::visit($this->user, $this->person->id, $this->doctor->id);
    $this->talk = TalkFixtures::on($this->booking);
    talkSays([TalkFixtures::heard(TalkFixtures::SAID)]);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** @param  list<array<string, mixed>>  $lines */
function talkSays(array $lines): void
{
    test()->ai->results['transcribe_track'] = ['segments' => $lines];
}

/** @return list<list<string|null>> what became of the tasks of the sound, the oldest first */
function talkTasks(): array
{
    return AiJob::query()->where('kind', 'transcribe_track')->orderBy('id')->get()->map(fn (AiJob $job): array => [$job->status, $job->error])->all();
}

it('writes down what was said, by whom, and where it stands in the recording', function (): void {
    $piece = $this->talk->piece('patient', 2, 'OggS the voice itself');

    $line = TranscriptSegment::query()->sole();
    expect($line->only(['consult_id', 'call_session_id', 'call_participant_id', 'recording_track_id', 'speaker_side', 'origin', 'seq', 'start_ms', 'end_ms', 'text_enc', 'confidence_bp', 'language']))
        ->toBe(['consult_id' => $this->talk->consultId, 'call_session_id' => $this->talk->session->id, 'call_participant_id' => $piece->call_participant_id,
            'recording_track_id' => $piece->id, 'speaker_side' => 'patient', 'origin' => 'after_call', 'seq' => 20001, 'start_ms' => 296000, 'end_ms' => 298000,
            'text_enc' => TalkFixtures::SAID, 'confidence_bp' => 9000, 'language' => 'bn'])
        ->and(DB::table('transcript_segments')->value('text_enc'))->not->toContain('ribs')
        ->and(talkTasks())->toBe([['succeeded', null]]);
    $job = AiJob::query()->sole();
    expect([$job->subject_id, $job->consult_id, $job->capability])->toBe([$piece->id, $this->talk->consultId, 'doctor.drafts'])
        ->and($this->ai->said())->toBe(['PUT /v1/sounds', 'POST /v1/jobs', 'DELETE /v1/jobs'])
        ->and($this->ai->calls[0]['body'])->toBe('OggS the voice itself')
        ->and(json_decode($this->ai->calls[1]['body'], true)['inputs'])->toBe(['speaker' => 'patient', 'piece' => 1, 'seconds' => 300]);
});

it('knows the doctor, the patient and somebody else apart', function (string $role, string $side): void {
    $this->talk->piece($role);

    expect(TranscriptSegment::query()->sole()->speaker_side)->toBe($side);
})->with([['doctor', 'doctor'], ['patient', 'patient'], ['caregiver', 'other']]);

it('hears a piece once when it is told twice', function (): void {
    $piece = $this->talk->piece('patient');
    $this->clock->advance('3 minutes');
    $this->talk->tell($piece);

    expect(talkTasks())->toBe([['succeeded', null]])->and($this->talk->lines())->toBe(['patient 1000 '.TalkFixtures::SAID]);
});

it('takes the lines of the larger file in the place of the old ones', function (): void {
    talkSays([TalkFixtures::heard('First words'), TalkFixtures::heard('Cut off', 5000)]);
    $piece = $this->talk->piece('patient');
    talkSays([TalkFixtures::heard('First words, all of them')]);
    $this->talk->larger($piece);

    expect(talkTasks())->toBe([['succeeded', null], ['succeeded', null]])->and($this->talk->lines())->toBe(['patient 1000 First words, all of them']);
});

it('keeps nothing of the short file when the larger one comes while the short one is heard', function (): void {
    $this->ai->results['transcribe_track'] = fn (): array => ['segments' => [TalkFixtures::heard(end($this->ai->sounds) === 'OggS whole' ? 'Whole' : 'Short')]];
    $piece = $this->talk->sealed('patient', 1, 'OggS short');
    $this->ai->meanwhile = function () use ($piece): void {
        $this->ai->meanwhile = null;
        $this->talk->larger($piece, 'OggS whole');
    };
    $this->talk->tell($piece);

    expect(talkTasks())->toBe([['failed', 'input_changed'], ['succeeded', null]])->and($this->talk->lines())->toBe(['patient 1000 Whole']);
});

it('counts a sentence in the seconds two pieces share once, whichever piece is heard first', function (array $order): void {
    // The second piece begins at 295,000. Its first line has its middle before the end of the first piece, its second line behind it.
    $said = [
        1 => [TalkFixtures::heard('Twice said', 296_000, 299_000)],
        2 => [TalkFixtures::heard('Twice said', 1000, 4000), TalkFixtures::heard('Only here', 4500, 8000)],
    ];
    $this->ai->results['transcribe_track'] = fn (array $task): array => ['segments' => $said[$task['inputs']['piece'] + 1]];
    foreach ($order as $no) {
        $this->talk->piece('patient', $no);
    }

    expect($this->talk->lines())->toBe(['patient 296000 Twice said', 'patient 299500 Only here']);
})->with([[[1, 2]], [[2, 1]]]);

it('keeps the shared seconds of the later piece when nobody could hear the one before', function (): void {
    $this->ai->error = 'bad_sound';
    $this->talk->piece('patient', 1);
    $this->ai->error = null;
    $this->talk->piece('patient', 2);

    expect(talkTasks())->toBe([['failed', 'bad_sound'], ['succeeded', null]])->and($this->talk->lines())->toBe(['patient 296000 '.TalkFixtures::SAID]);
});

it('lets the doctor and the patient speak at the same time', function (): void {
    $this->talk->piece('doctor');
    $this->talk->piece('patient', 2);

    expect($this->talk->lines())->toBe(['doctor 1000 '.TalkFixtures::SAID, 'patient 296000 '.TalkFixtures::SAID]);
});

it('takes silence for an answer, and never asks about a picture', function (): void {
    talkSays([]);
    $this->talk->piece('patient');
    $this->talk->tell($this->talk->sealed('patient', 1, 'a film', ['kind' => 'video']));

    expect(talkTasks())->toBe([['succeeded', null]])->and($this->talk->lines())->toBe([]);
});

it('keeps nothing of an answer that is not the agreed one', function (array $segments): void {
    talkSays($segments);
    $this->talk->piece('patient');

    expect(talkTasks())->toBe([['failed', 'bad_answer']])->and(TranscriptSegment::query()->count())->toBe(0);
})->with([
    'ends before it begins' => [[[...TalkFixtures::heard('Words'), 'end_ms' => 1]]],
    'another field' => [[[...TalkFixtures::heard('Words'), 'advice' => 'Take two']]],
    'no words' => [[TalkFixtures::heard(' ')]],
    'a language nobody agreed on' => [[[...TalkFixtures::heard('Words'), 'language' => 'fr']]],
    'more lines than can be' => [array_fill(0, 2001, TalkFixtures::heard('Words'))],
    'after one good line' => [[TalkFixtures::heard('Words'), [...TalkFixtures::heard('Words'), 'confidence_bp' => 10001]]],
]);

/* Who may be listened to. */

it('opens no sound without the yes of everybody', function (string $who, string $code): void {
    $piece = $this->talk->sealed('patient');
    match ($who) {
        'the office' => AiServiceFake::setting('doctor.drafts', false),
        'the patient' => app(SetAiListening::class)->handle($this->user, $this->person->id, false),
        'the consult' => DB::table('consults')->where('id', $this->talk->consultId)->update(['ai_listening_allowed' => false]),
        'the doctor' => DoctorConsentRecord::factory()->create(['doctor_id' => $this->doctor->id, 'action' => 'withdrawn']),
    };
    $this->talk->tell($piece);

    expect(talkTasks())->toBe([['switched_off', $code]])->and($this->ai->calls)->toBe([])->and($this->talk->recording->refresh()->transcript_opened_at)->toBeNull();
})->with([['the office', 'switch_off'], ['the patient', 'person_said_no'], ['the consult', 'person_said_no'], ['the doctor', 'doctor_has_not_agreed']]);

it('ends clean when the way to the sound is shut', function (array $recording, array $end): void {
    $piece = $this->talk->sealed('patient');
    $this->talk->recording->forceFill($recording)->save();
    $this->talk->tell($piece);

    expect(talkTasks())->toBe([$end])->and($this->ai->sounds)->toBe([])->and($this->ai->tasks)->toBe([])->and($this->talk->lines())->toBe([])
        ->and(DB::table('failed_jobs')->count())->toBe(0);
})->with([
    'only the consent by voice was kept' => [['mode' => 'audio_only', 'keep_from_ms' => 0], ['switched_off', 'person_said_no']],
    'deleted' => [['status' => 'deleted', 'deleted_at' => '2027-01-15 06:00:00'], ['failed', 'subject_gone']],
]);

it('sends no sound that is larger than the service takes', function (): void {
    $this->talk->tell($this->talk->sealed('patient', 1, 'OggS', ['size_bytes' => 8 * 1_048_576 + 1]));

    expect(talkTasks())->toBe([['failed', 'too_big']])->and($this->ai->sounds)->toBe([])->and($this->ai->tasks)->toBe([]);
});

it('lets no company outside listen', function (): void {
    AiVendor::query()->where('key', 'test_vendor')->update(['is_active' => true, 'terms_ref' => 'a contract for tests']);
    AiServiceFake::setting('ai.vendor_mode', 'test_vendor');
    AiServiceFake::setting('ai.adapter.stt_batch', 'test_vendor');
    $this->talk->piece('patient');

    expect(talkTasks())->toBe([['unavailable', 'outside_not_allowed']])->and($this->ai->calls)->toBe([])
        ->and($this->talk->recording->refresh()->transcript_opened_at)->toBeNull();
});

it('does not listen to a consult that is closed', function (): void {
    $piece = $this->talk->sealed('patient');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('consults')->where('id', $this->talk->consultId)->update(['status' => 'closed']);
    DB::statement('SET LOCAL session_replication_role = origin');
    $this->talk->tell($piece);

    expect(talkTasks())->toBe([])->and($this->ai->calls)->toBe([]);
});

/* The consent is taken back in the call: the recording is shut for everybody (WP-16b), and what was made from it goes. */

it('takes the words away when the consent is taken back in the call, and listens to no more of it', function (): void {
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server);
    $scene->talking(60);
    $line = TranscriptSegment::factory()->create(['call_participant_id' => CallParticipant::query()->where('call_session_id', $scene->session()->id)->where('role', 'patient')->sole()->id]);
    $draft = AiDraft::factory()->create(['consult_id' => $scene->consultId, 'person_id' => $scene->person->id, 'kind' => 'soap', 'for_doctor_id' => $scene->doctor->id, 'status' => 'ready']);
    $open = AiJob::factory()->create(['kind' => 'transcribe_track', 'status' => 'queued', 'consult_id' => $scene->consultId]);
    app()->forgetScopedInstances();
    app(TakeConsentBack::class)->handle($scene->patient, $scene->consultId);

    expect(TranscriptSegment::query()->whereKey($line->id)->exists())->toBeFalse()
        ->and($draft->refresh()->only(['status', 'content_enc']))->toBe(['status' => 'discarded', 'content_enc' => null])
        ->and([$open->refresh()->status, $open->error])->toBe(['switched_off', 'person_said_no']);
});

it('keeps nothing of a piece that is heard while the consent is taken back, or told after it', function (): void {
    $back = fn () => DB::table('call_sessions')->where('id', $this->talk->session->id)->update(['ended_at' => now(), 'end_reason' => 'consent_withdrawn']);
    $this->ai->meanwhile = $back;
    $this->talk->piece('patient');
    $sent = count($this->ai->calls);
    $this->talk->piece('patient', 2);

    expect(talkTasks())->toBe([['switched_off', 'person_said_no'], ['switched_off', 'person_said_no']])->and($this->talk->lines())->toBe([])
        ->and($this->ai->tasks)->toBe([])->and($this->ai->calls)->toHaveCount($sent);
});

/* Without the AI everything goes on. */

it('leaves the task open while the service is away, and hears the piece when it is back', function (): void {
    Queue::fake();
    $piece = $this->talk->sealed('patient');
    app(HearPiece::class)->handle($piece->id);
    $job = AiJob::query()->sole();
    $this->ai->silent = ['PUT'];
    expect(app(RunTask::class)->step($job->id))->toBeTrue()->and($job->refresh()->status)->toBe('running');
    $this->ai->silent = [];
    expect(app(RunTask::class)->step($job->id))->toBeFalse()->and($this->talk->lines())->toBe(['patient 1000 '.TalkFixtures::SAID]);
});

it('carries ids in the queue and nothing else', function (): void {
    Queue::fake();
    $this->talk->piece('patient');

    $jobs = collect(Queue::pushedJobs())->flatten(1)->pluck('job');
    expect($jobs->filter(fn (object $job): bool => str_contains($job::class, 'HearPieceJob')))->toHaveCount(1)
        ->and(serialize($jobs->all()))->not->toContain('made up voice')->not->toContain($this->person->id);
});
