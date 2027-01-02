<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Watching\DropCopies;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Calls\Enums\CopyKind;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Jobs\ClearReplaysJob;
use App\Modules\Calls\Jobs\ComposeReplayJob;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingAccessLog;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingReplayFile;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\MayWatch;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Support\Models\Complaint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\CallScene;
use Tests\Support\ClearTracks;
use Tests\Support\ContentFixtures;
use Tests\Support\FakeJoiner;
use Tests\Support\FakeRecorder;
use Tests\Support\FlowsFixtures;
use Tests\Support\IncidentFixtures;

uses(RefreshDatabase::class);

/* plan-WP-16 decisions 30 to 35: who may watch, the copy that is made for it, the stream and the line in the log. */

/** A consult that is over with all its pieces sealed. */
function watch16_over(): CallScene
{
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server);
    $scene->talking(330);
    app()->forgetScopedInstances();
    app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    RecordingTrack::query()->get()->each(fn (RecordingTrack $one) => ClearTracks::arrive($one));
    $scene->clock->advance('1 minute');
    app()->forgetScopedInstances();
    BringBackupInJob::dispatchSync();
    test()->joiner = FakeJoiner::bind();

    return $scene;
}

function watch16_url(CallScene $scene, bool $isDoctor = false): string
{
    return ($isDoctor ? '/console' : "/app/people/{$scene->person->id}")."/consults/{$scene->consultId}/recording";
}

/** Until the copy is ready, as the queue would do it. */
function watch16_compose(): void
{
    for ($i = 0; $i < 10 && RecordingReplay::query()->whereIn('status', ['queued', 'composing'])->exists(); $i++) {
        app()->call([new ComposeReplayJob(RecordingReplay::query()->whereIn('status', ['queued', 'composing'])->value('id')), 'handle']);
    }
}

function watch16_as(User $user, bool $fresh = true): void
{
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $surface = match ($user->account_kind) {
        'doctor' => Surface::Console,
        'staff' => Surface::Admin,
        default => Surface::PatientWeb,
    };
    $session = FlowsFixtures::webSession($user, $surface);
    DeviceSession::query()->where('user_id', $user->id)->update(['step_up_at' => $fresh ? now() : null]);
    test()->actingAs($user)->withSession($session);
}

afterEach(function (): void {
    (test()->joiner ?? null)?->remove();
    ContentFixtures::removeObjects();
});

it('makes one film for each person, once for everybody, and plays it 1 MB at a time', function (): void {
    $scene = watch16_over();
    Queue::fake();
    watch16_as($scene->patient);
    $this->postJson(watch16_url($scene))->assertOk()->assertJson(['copy' => 'making', 'films' => []]);
    watch16_as($scene->doctorLogin);
    $this->postJson(watch16_url($scene, true))->assertOk()->assertJson(['copy' => 'making']);
    expect(RecordingReplay::query()->count())->toBe(1);
    Queue::assertPushed(ComposeReplayJob::class, 1);

    watch16_compose();
    expect(RecordingReplay::query()->sole()->status)->toBe('ready')->and(RecordingReplayFile::query()->count())->toBe(2)->and(test()->joiner->isEmpty())->toBeTrue();
    $sealed = StoredFile::query()->findOrFail(RecordingReplayFile::query()->first()->file_id);
    expect($sealed->bucket->value)->toBe('replay-cache')->and($sealed->encryption->value)->toBe('pieces');

    watch16_as($scene->patient);
    $films = $this->postJson(watch16_url($scene))->assertOk()->assertJson(['copy' => 'ready'])->json('films');
    expect($films)->toHaveCount(2)->and(array_column($films, 'role'))->toEqualCanonicalizing(['doctor', 'patient']);
    $answer = $this->get($films[0]['url'], ['Range' => 'bytes=0-']);
    $answer->assertStatus(206)->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Content-Disposition', 'inline');
    expect(strlen((string) $answer->getContent()))->toBeLessThanOrEqual(1024 * 1024);
    $this->get($films[0]['url'])->assertStatus(400);

    $line = RecordingAccessLog::query()->sole();
    expect($line->only(['user_id', 'role', 'purpose', 'basis_type']))->toBe(['user_id' => $scene->patient->id, 'role' => 'PAT', 'purpose' => 'patient_replay', 'basis_type' => null]);
});

it('plays nothing without an open line, for nobody else, and not after the time', function (): void {
    $scene = watch16_over();
    watch16_as($scene->patient);
    $this->postJson(watch16_url($scene))->assertOk();
    watch16_compose();
    $url = $this->postJson(watch16_url($scene))->json('films.0.url');
    $play = fn () => $this->get($url, ['Range' => 'bytes=0-'])->getStatusCode();
    expect($play())->toBe(206);

    watch16_as(CallScene::booked()->patient);
    expect($play())->toBe(404);

    watch16_as($scene->patient);
    $this->postJson(watch16_url($scene).'/close')->assertNoContent();
    expect(RecordingAccessLog::query()->sole()->ended_at)->not->toBeNull()->and($play())->toBe(404);

    $url = $this->postJson(watch16_url($scene))->json('films.0.url');
    expect($play())->toBe(206);
    Recording::query()->update(['patient_replay_until' => now()->subSecond()]);
    app()->forgetScopedInstances();
    expect($play())->toBe(404);
    $this->postJson(watch16_url($scene))->assertNotFound();
    $this->get(watch16_url($scene))->assertOk()->assertInertia(fn ($page) => $page->component('patient/recordings/show')->where('urls.play', null)->where('request', null)->etc());
});

it('asks for the PIN again and waits after a PIN reset', function (): void {
    $scene = watch16_over();
    watch16_as($scene->patient, fresh: false);
    $this->postJson(watch16_url($scene))->assertForbidden()->assertJson(['code' => 'step_up_required']);
    $scene->patient->forceFill(['pin_reset_at' => now()->subHours(2)])->save();
    watch16_as($scene->patient->refresh());
    $this->postJson(watch16_url($scene))->assertStatus(409)->assertJson(['code' => 'cooloff_active']);
    expect(RecordingReplay::query()->count())->toBe(0);
});

it('ends a viewing after five minutes of silence, and a copy after its time', function (): void {
    $scene = watch16_over();
    watch16_as($scene->patient);
    $this->postJson(watch16_url($scene))->assertOk();
    watch16_compose();
    $this->postJson(watch16_url($scene))->assertOk();
    $scene->clock->advance('200 seconds');
    dispatch_sync(new ClearReplaysJob);
    expect(RecordingAccessLog::query()->sole()->ended_at)->toBeNull();
    $scene->clock->advance('200 seconds');
    dispatch_sync(new ClearReplaysJob);
    expect(RecordingAccessLog::query()->sole()->ended_at)->not->toBeNull()->and(RecordingReplay::query()->sole()->status)->toBe('ready');

    $scene->clock->advance('25 hours');
    dispatch_sync(new ClearReplaysJob);
    expect(RecordingReplay::query()->sole()->status)->toBe('expired')
        ->and(StoredFile::query()->where('bucket', 'replay-cache')->whereNull('deleted_at')->count())->toBe(0)
        ->and(StoredFile::query()->where('bucket', 'recordings')->whereNull('deleted_at')->count())->toBeGreaterThan(0);
});

it('goes on with the second film when the joiner was away after the first', function (): void {
    $scene = watch16_over();
    $joiner = test()->joiner;
    $joiner->meanwhile = fn () => $joiner->isAway = true;
    watch16_as($scene->patient);
    $this->postJson(watch16_url($scene))->assertOk()->assertJson(['copy' => 'making']);
    expect(RecordingReplay::query()->sole()->only(['status', 'tries']))->toBe(['status' => 'queued', 'tries' => 0])->and(RecordingReplayFile::query()->count())->toBe(1);

    $joiner->isAway = false;
    $scene->clock->advance('61 seconds');
    dispatch_sync(new ClearReplaysJob);
    expect(RecordingReplay::query()->sole()->only(['status', 'tries']))->toBe(['status' => 'ready', 'tries' => 0])->and(RecordingReplayFile::query()->count())->toBe(2);
});

it('tries a film twice, says that it failed, and lets the next person ask again', function (): void {
    $scene = watch16_over();
    test()->joiner->fails = 'unreadable';
    watch16_as($scene->patient);
    $this->postJson(watch16_url($scene))->assertOk();
    watch16_compose();
    expect(RecordingReplay::query()->sole()->only(['status', 'tries']))->toBe(['status' => 'failed', 'tries' => 2])->and(test()->joiner->isEmpty())->toBeTrue();

    test()->joiner->fails = null;
    $this->postJson(watch16_url($scene))->assertOk()->assertJson(['copy' => 'making']);
    watch16_compose();
    expect(RecordingReplay::query()->where('status', 'ready')->count())->toBe(1);
});

it('leaves a copy dropped that was dropped while its last film was made', function (?string $fails): void {
    $scene = watch16_over();
    // Asking makes the films at once here, so what happens meanwhile is laid out first: one film in peace, the copy dropped during the second.
    $joiner = test()->joiner;
    $joiner->meanwhile = function () use ($joiner, $fails): void {
        $joiner->meanwhile = function () use ($joiner, $fails): void {
            $joiner->fails = $fails;
            app(DropCopies::class)->one(RecordingReplay::query()->sole()->id, 'a larger file of a piece was sealed');
        };
    };
    watch16_as($scene->patient);
    $this->postJson(watch16_url($scene))->assertOk();
    watch16_compose();
    expect(count($joiner->orders))->toBe(2)->and($joiner->meanwhile)->toBeNull()->and(RecordingReplay::query()->sole()->status)->toBe('expired');
})->with(['it works' => [null], 'it fails' => ['unreadable']]);

it('gives staff exactly what their role and the case allow', function (string $role, CaseKind $case, ?CopyKind $kind): void {
    $scene = watch16_over();
    $staff = AccessFixtures::staff([$role], $role === 'SUP' ? null : 'Sample Staff', $role === 'SUP' ? 'doctor' : 'staff');
    $recording = Recording::query()->sole();
    $id = match ($case) {
        CaseKind::QualitySample => QualityReview::factory()->create(['consult_id' => $scene->consultId, 'reviewer_id' => $staff->id])->id,
        CaseKind::Complaint => Complaint::factory()->create(['consult_id' => $scene->consultId, 'category' => 'doctor_conduct', 'assigned_to' => $staff->id])->id,
        CaseKind::Incident => IncidentFixtures::taken($staff, ['consult_id' => $scene->consultId])->id,
        CaseKind::Request => RecordingRequest::factory()->create(['recording_id' => $recording->id, 'status' => 'approved', 'approved_by' => User::factory()->create()->id])->id,
    };
    app()->forgetScopedInstances();
    $may = app(MayWatch::class);
    $pass = $may->asStaff($staff, $recording, $case, $id, 'the patient complained');

    expect($pass?->kind)->toBe($kind)
        ->and($may->asStaff($staff, $recording, $case, $id, 'too short'))->toBeNull()
        ->and($may->asStaff($staff, $recording, $case, (string) Str::uuid7(), 'the patient complained'))->toBeNull();
})->with([
    'medical lead, own sample' => ['ML', CaseKind::QualitySample, CopyKind::Full],
    'medical lead, complaint' => ['ML', CaseKind::Complaint, CopyKind::Full],
    'admin, incident' => ['ADM', CaseKind::Incident, CopyKind::Full],
    'operations, complaint: the sound' => ['OPS', CaseKind::Complaint, CopyKind::Sound],
    'supervisor, complaint: the sound' => ['SUP', CaseKind::Complaint, CopyKind::Sound],
    'operations, request: the sound' => ['OPS', CaseKind::Request, CopyKind::Sound],
    'operations have no samples' => ['OPS', CaseKind::QualitySample, null],
    'operations have no incidents' => ['OPS', CaseKind::Incident, null],
    'finance never' => ['FIN', CaseKind::Complaint, null],
]);

it('opens the recording to whoever looks into an open incident, and never by one they wrote down, with any of their logins', function (string $who, bool $opens): void {
    $scene = watch16_over();
    $staff = AccessFixtures::staff(['ML']);
    $other = User::factory()->kind('doctor')->create();
    if (str_starts_with($who, 'their other login')) {
        $staff->forceFill(['phone_enc' => '+8801712000997', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801712000997')])->save();
        $other->forceFill(['phone_enc' => $staff->phone_enc, 'phone_hash' => $staff->phone_hash])->save();
    }
    $values = ['consult_id' => $scene->consultId, 'reported_by' => str_starts_with($who, 'they themselves') ? $staff->id : $other->id];
    $incident = match (true) {
        str_contains($who, 'it is closed') => IncidentFixtures::closed($staff, $values),
        str_contains($who, 'has done something') => IncidentFixtures::acted($staff, $values),
        str_contains($who, 'look into it') => IncidentFixtures::taken($staff, $values),
        str_contains($who, 'another one has it') => IncidentFixtures::taken(AccessFixtures::staff(['ADM']), $values),
        default => IncidentFixtures::reported($values),
    };
    app()->forgetScopedInstances();

    expect(app(MayWatch::class)->asStaff($staff, Recording::query()->sole(), CaseKind::Incident, $incident->id, 'the patient complained') !== null)->toBe($opens);
})->with([
    ['they themselves', false],
    ['they themselves, who look into it too', false],
    ['their other login', false],
    ['their other login, and they look into it', false],
    ['somebody else, and nobody has it', false],
    ['somebody else, and another one has it', false],
    ['somebody else, and they look into it', true],
    ['somebody else, and the reader has done something', true],
    ['somebody else, and it is closed', false],
]);

it('lets the supervisor of the shift listen on the surface they work on', function (): void {
    $scene = watch16_over();
    $lead = AccessFixtures::staff(['SUP'], null, 'doctor');
    $case = Complaint::factory()->create(['consult_id' => $scene->consultId, 'category' => 'doctor_conduct', 'assigned_to' => $lead->id])->id;
    $ask = fn () => $this->postJson('/console/recordings/'.Recording::query()->value('id').'/open', ['case' => 'complaint', 'case_id' => $case, 'reason' => 'the patient complained']);
    watch16_as($lead);
    $ask()->assertOk()->assertJson(['copy' => 'making']);
    watch16_compose();
    $url = (string) $ask()->assertJson(['copy' => 'ready'])->json('films.0.url');

    expect($url)->toContain('/console/media/recordings/')->and(RecordingReplay::query()->sole()->kind)->toBe('sound')
        ->and($this->get($url, ['Range' => 'bytes=0-'])->getStatusCode())->toBe(206);
});

it('gives a copy for operations no picture at all', function (): void {
    $scene = watch16_over();
    $staff = AccessFixtures::staff(['OPS']);
    $case = Complaint::factory()->create(['consult_id' => $scene->consultId, 'category' => 'doctor_conduct', 'assigned_to' => $staff->id])->id;
    $ask = fn () => $this->postJson('/admin/recordings/'.Recording::query()->value('id').'/open', ['case' => 'complaint', 'case_id' => $case, 'reason' => 'the patient complained']);
    watch16_as($staff);
    $ask()->assertOk()->assertJson(['copy' => 'making']);
    watch16_compose();
    $url = $ask()->assertJson(['copy' => 'ready'])->json('films.0.url');

    expect(RecordingReplay::query()->sole()->kind)->toBe('sound')->and(array_merge(...array_column(test()->joiner->orders, 'v')))->toBe([])
        ->and($this->get($url, ['Range' => 'bytes=0-'])->getStatusCode())->toBe(206)
        ->and(RecordingAccessLog::query()->sole()->only(['purpose', 'reason', 'basis_type', 'basis_id']))->toBe(['purpose' => 'complaint', 'reason' => 'the patient complained', 'basis_type' => 'complaint', 'basis_id' => $case])
        ->and(DB::table('access_logs')->where('person_id', $scene->person->id)->where('user_id', $staff->id)->where('basis', 'staff_permission')->count())->toBe(1);
    // The case goes to somebody else: the next MB is refused.
    DB::table('complaints')->update(['assigned_to' => AccessFixtures::staff(['OPS'])->id]);
    app()->forgetScopedInstances();
    expect($this->get($url, ['Range' => 'bytes=0-'])->getStatusCode())->toBe(404);
});
