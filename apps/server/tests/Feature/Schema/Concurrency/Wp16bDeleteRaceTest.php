<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Modules\Accounts\Actions\DataRights\PlaceLegalHold;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Calls\Actions\Recording\DeleteOldRecording;
use App\Modules\Calls\Models\Recording;
use App\Modules\Support\Actions\Complaints\FileComplaint;
use App\Modules\Support\Models\Complaint;
use Tests\Support\AccessFixtures;
use Tests\Support\CallScene;
use Tests\Support\FakeRecorder;
use Tests\Support\IncidentFixtures;
use Tests\Support\RacePair;

/*
 * Race C8 (plan-WP-16 "Lock order"): the end of the time of a recording against everything that keeps it (a legal hold, a complaint, an
 * incident, a request, a quality review), on two connections that commit, both orders and both levels. Whoever needs it wins, or the
 * recording was gone before they came.
 */

beforeEach(function (): void {
    $this->pair = new RacePair;
    $this->scene = $scene = CallScene::inARace($this->pair);
    FakeRecorder::bind($scene->server);
    [$this->recordingId, $admin] = $this->pair->committed(fn (): array => [
        Recording::factory()->create(['consult_id' => $scene->consultId, 'status' => 'ready', 'mode' => 'audio_only', 'started_at' => $scene->clock->now()->subYears(5), 'retention_until' => $scene->clock->now()->subDay()])->id,
        AccessFixtures::staff(['ADM']),
    ]);
    $id = $this->recordingId;
    $this->delete = function () use ($id): bool {
        app()->forgetScopedInstances();

        return app(DeleteOldRecording::class)->handle($id);
    };
    $this->keep = [
        'hold' => function () use ($scene, $admin): void {
            app()->forgetScopedInstances();
            // After the line above, which forgets this one too.
            app()->instance(StepUpGate::class, new class implements StepUpGate
            {
                public function isFresh(): bool
                {
                    return true;
                }
            });
            app(PlaceLegalHold::class)->handle($admin, 'consult', $scene->consultId, 'Court order 12 of 2027, Barguna');
        },
        'complaint' => function () use ($scene): void {
            app()->forgetScopedInstances();
            app(FileComplaint::class)->handle($scene->patient, 'doctor_conduct', 'The doctor did not listen to me', false, $scene->bookingId);
        },
        // One a doctor files names no person, and one that is moved to another subject begins to need the recording.
        'complaint without a person' => fn () => Complaint::factory()->create(['consult_id' => $scene->consultId, 'category' => 'doctor_conduct', 'person_id' => null]),
        'complaint about the visit' => fn () => Complaint::factory()->create(['booking_id' => $scene->bookingId, 'consult_id' => null, 'category' => 'privacy', 'person_id' => null]),
        'incident' => fn () => IncidentFixtures::reported(['consult_id' => $scene->consultId]),
        'request' => fn () => RecordingRequest::factory()->create(['recording_id' => $id]),
        'review' => fn () => QualityReview::factory()->create(['consult_id' => $scene->consultId]),
    ];
    $this->after = fn (): array => $this->pair->on(fn (): array => [Recording::query()->findOrFail($id)->status, LegalHold::query()->count() + Complaint::query()->count() + Incident::query()->count() + RecordingRequest::query()->count() + QualityReview::query()->count()]);
});

afterEach(function (): void {
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

const DELETE16_NEEDS = ['hold', 'complaint', 'complaint without a person', 'complaint about the visit', 'incident', 'request', 'review'];

it('C8: keeps the recording when whoever needs it was there first', function (string $what, string $level): void {
    $answer = $this->pair->raceThenAgain($level, $this->keep[$what], $this->delete);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and(($this->after)())->toBe(['ready', 1]);
})->with(DELETE16_NEEDS)->with(RacePair::LEVELS);

it('C8: was gone before whoever needs it came', function (string $what, string $level): void {
    $answer = $this->pair->raceThenAgain($level, $this->delete, $this->keep[$what]);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and(($this->after)())->toBe(['deleted', 1]);
})->with(DELETE16_NEEDS)->with(RacePair::LEVELS);
