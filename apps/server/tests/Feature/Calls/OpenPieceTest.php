<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Calls\Actions\Consent\TakeConsentBack;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Enums\OpenFor;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\OpenPiece;
use App\Modules\Calls\Support\PieceShut;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallScene;
use Tests\Support\ClearTracks;
use Tests\Support\ContentFixtures;
use Tests\Support\FakeRecorder;

uses(RefreshDatabase::class);

/* plan-WP-16, Interfaces: a sealed piece opens for a purpose, and the consent for that purpose is asked at every opening (CR-07). */

/** A consult that is over, with its first voice sealed. */
function open16_sealed(bool $ai = true): CallScene
{
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server);
    DB::table('consults')->where('id', $scene->consultId)->update(['ai_listening_allowed' => $ai]);
    $scene->talking(330);
    ClearTracks::arrive(RecordingTrack::query()->where('kind', 'audio')->orderBy('id')->firstOrFail());
    app()->forgetScopedInstances();
    app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    $scene->clock->advance('1 minute');
    app()->forgetScopedInstances();
    BringBackupInJob::dispatchSync();

    return $scene;
}

function open16_read(OpenFor $for): string
{
    app()->forgetScopedInstances();
    $piece = RecordingTrack::query()->whereNotNull('file_id')->sole();
    try {
        return implode('', iterator_to_array(app(OpenPiece::class)->bytes($piece->id, $for), false));
    } catch (PieceShut $shut) {
        return "shut: {$shut->why}";
    }
}

afterEach(fn () => ContentFixtures::removeObjects());

it('gives the machine the voice, and leaves one line for the consult', function (): void {
    open16_sealed();
    $lines = fn (): int => DB::table('audit_logs')->where('action', 'recording.transcript_opened')->count();

    expect(open16_read(OpenFor::Transcript))->toBe(ClearTracks::sound())->and(open16_read(OpenFor::Transcript))->toBe(ClearTracks::sound())->and($lines())->toBe(1);
});

it('stays shut for the machine without a yes for it, now or at the start', function (): void {
    $scene = open16_sealed(ai: false);
    expect(open16_read(OpenFor::Transcript))->toBe('shut: ai_off')->and(open16_read(OpenFor::Replay))->toBe(ClearTracks::sound());

    DB::table('consults')->where('id', $scene->consultId)->update(['ai_listening_allowed' => true]);
    app(SetAiListening::class)->handle($scene->patient, $scene->person->id, false);
    expect(open16_read(OpenFor::Transcript))->toBe('shut: ai_off')->and(open16_read(OpenFor::Replay))->toBe(ClearTracks::sound());

    app(SetAiListening::class)->handle($scene->patient, $scene->person->id, true);
    DoctorConsentRecord::factory()->create(['doctor_id' => $scene->doctor->id, 'action' => 'withdrawn']);
    expect(open16_read(OpenFor::Transcript))->toBe('shut: doctor_consent');
});

it('opens for a review only while one is open', function (): void {
    $scene = open16_sealed();
    expect(open16_read(OpenFor::Review))->toBe('shut: no_review');
    $review = QualityReview::factory()->create(['consult_id' => $scene->consultId]);
    expect(open16_read(OpenFor::Review))->toBe(ClearTracks::sound());
    $review->update(['status' => 'done', 'done_at' => now(), 'total_score' => 80, 'scores' => ['listens' => 2]]);

    expect(open16_read(OpenFor::Review))->toBe('shut: no_review');
});

it('stays shut for everybody once the consent was taken back in the call, and when it is deleted', function (): void {
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server);
    $scene->talking(330);
    ClearTracks::arrive(RecordingTrack::query()->where('kind', 'audio')->orderBy('id')->firstOrFail());
    app()->forgetScopedInstances();
    app(TakeConsentBack::class)->handle($scene->patient, $scene->consultId);
    $scene->clock->advance('1 minute');
    app()->forgetScopedInstances();
    BringBackupInJob::dispatchSync();
    expect(array_map(open16_read(...), OpenFor::cases()))->toBe(array_fill(0, 3, 'shut: consent_withdrawn'));

    Recording::query()->update(['status' => 'deleted', 'deleted_at' => now()]);
    expect(open16_read(OpenFor::Replay))->toBe('shut: gone');
});

it('gives the machine nothing when only the consent was kept', function (): void {
    open16_sealed();
    DB::table('recordings')->update(['mode' => 'audio_only', 'video_retention_until' => null, 'keep_from_ms' => 0]);

    expect(open16_read(OpenFor::Transcript))->toBe('shut: ai_off');
});
