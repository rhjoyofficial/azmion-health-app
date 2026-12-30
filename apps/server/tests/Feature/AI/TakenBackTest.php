<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Jobs\DueBriefsJob;
use App\Modules\AI\Jobs\ThrowAwayOldJob;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use App\Modules\Booking\Jobs\PurgeIntakeAfterYearsJob;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AiServiceFake;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * What the patient takes back leaves our rows and the AI service too (plan-WP-20 decision 12), from the "delete" of the patient on. It
 * does not wait for a new brief: there may never be one.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    $this->ai = VisitAiFixtures::service();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = VisitAiFixtures::visit($this->user, $this->person->id, RosterFixtures::doctor(['DUT'])->id);
    $this->clock->advance('135 minutes');
    $this->delete = function (): void {
        PeopleFixtures::web($this->user);
        PeopleFixtures::form('delete', IntakeFixtures::url($this->booking, 'voice-note'), [], IntakeFixtures::page($this->booking))->assertSessionHasNoErrors();
        expect(VoiceNote::query()->count())->toBe(0);
    };
    /** Every word the AI wrote, as it can be read from the rows. @return list<string> */
    $this->words = fn (): array => [
        ...AiDraftItem::query()->orderBy('sort')->get()->map(fn (AiDraftItem $item): string => $item->text_enc)->all(),
        ...AiDraft::query()->whereNotNull('content_enc')->pluck('kind')->all(),
    ];
    /** A brief about the recording alone. */
    $this->brief = function (string $ref = 's1'): void {
        $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('complaint', 'Night cough', [$ref])]];
        VisitAiFixtures::speaks($this->booking);
        app()->call([new DueBriefsJob, 'handle']);
        expect(AiDraftItem::query()->count())->toBe(2);
    };
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('leaves no word of a recording the patient deletes, also when no new brief comes', function (Closure $why): void {
    ($this->brief)();
    $why->call($this);
    ($this->delete)();

    expect(($this->words)())->toBe([])->and(AiDraft::query()->pluck('status')->unique()->all())->toBe(['discarded'])
        ->and($this->ai->tasks)->toBe([])->and($this->ai->sounds)->toBe([]);
})->with([
    'nothing else is left' => [fn () => null],
    'the brief is switched off' => [fn () => AiServiceFake::setting('doctor.brief', false)],
    'the summary is switched off' => [fn () => AiServiceFake::setting('doctor.voice_note_summary', false)],
    'the consult is far away again' => [fn () => AiServiceFake::setting('ai.brief_minutes_before', 15)],
    'the workers stand still' => [fn () => Queue::fake()],
]);

it('takes a brief along that heard the recording and does not name it', function (): void {
    ($this->brief)('s9');
    expect(AiDraftItem::query()->whereNull('source_id')->count())->toBe(1);
    ($this->delete)();

    expect(($this->words)())->toBe([]);
});

it('takes the whole brief along, also what the form said, and makes a new one from the form', function (): void {
    VisitAiFixtures::speaks($this->booking);
    $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('complaint', VisitAiFixtures::LINE, ['s1']), VisitAiFixtures::line('other', 'Night cough', ['s1', 's3'])]];
    VisitAiFixtures::writes($this->booking);
    $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('complaint', 'Fever', ['s1'])]];
    ($this->delete)();

    expect(($this->words)())->toBe(['Fever', 'pre_visit_brief'])->and($this->ai->calls[array_key_last($this->ai->calls) - 1]['body'])->not->toContain(VisitAiFixtures::SAID);
});

it('leaves no word of the old recording when the patient records anew', function (): void {
    ($this->brief)();
    Queue::fake();
    VisitAiFixtures::speaks($this->booking, 'OggS another made up sound');

    expect(($this->words)())->toBe([]);
});

it('leaves no word of an answer the patient empties; one that is only changed stays until the new brief is there', function (): void {
    VisitAiFixtures::writes($this->booking);
    Queue::fake();
    VisitAiFixtures::writes($this->booking, ['q1' => 'Chest pain since today', 'q2' => 'this_week']);
    expect(($this->words)())->toHaveCount(4);

    VisitAiFixtures::writes($this->booking, ['q2' => 'this_week']);
    expect(($this->words)())->toBe([]);
});

it('ends the task that is just hearing the recording, and the service forgets the sound', function (): void {
    $this->ai->running = 99;
    VisitAiFixtures::speaks($this->booking);
    $job = AiJob::query()->where('status', 'running')->sole();
    expect($this->ai->tasks)->toHaveCount(1)->and($this->ai->sounds)->toHaveCount(1);
    ($this->delete)();

    // The worker comes back for the answer.
    expect(app(RunTask::class)->step($job->id))->toBeFalse()->and([$job->refresh()->status, $job->error])->toBe(['failed', 'subject_gone'])
        ->and($this->ai->tasks)->toBe([])->and($this->ai->sounds)->toBe([])->and(($this->words)())->toBe([]);
});

it('ends the task that is just writing a brief from the recording, and keeps nothing of it', function (): void {
    VisitAiFixtures::speaks($this->booking);
    $this->ai->running = 99;
    VisitAiFixtures::writes($this->booking);
    $job = AiJob::query()->where('status', 'running')->sole();
    ($this->delete)();
    expect(app(RunTask::class)->step($job->id))->toBeFalse()->and([$job->refresh()->status, $job->error])->toBe(['failed', 'input_changed'])
        ->and($this->ai->deleted)->toContain($job->id)->and(($this->words)())->toBe([]);

    foreach ($this->ai->tasks as $task) {
        expect((string) json_encode($task))->not->toContain(VisitAiFixtures::SAID);
    }
});

it('is done by a job when it cannot be done inside the request, and the patient sees no error', function (): void {
    ($this->brief)();
    Queue::fake();
    DB::statement('ALTER TABLE ai_draft_items RENAME TO ai_draft_items_away');
    ($this->delete)();
    DB::statement('ALTER TABLE ai_draft_items_away RENAME TO ai_draft_items');
    Queue::assertPushedOn('critical', ThrowAwayOldJob::class, fn (ThrowAwayOldJob $job): bool => $job->bookingId === $this->booking->id);

    app()->call([new ThrowAwayOldJob($this->booking->id), 'handle']);
    expect(($this->words)())->toBe([]);
});

it('takes the words of the AI along when the years of the form and the recording are over, and asks for nothing', function (): void {
    VisitAiFixtures::speaks($this->booking);
    VisitAiFixtures::writes($this->booking);
    expect(($this->words)())->not->toBe([]);
    $jobs = AiJob::query()->count();
    $this->clock->set('2033-01-20 04:00:00');
    app(Partitions::class)->ensureAll();
    app()->call([new PurgeIntakeAfterYearsJob, 'handle']);

    expect([IntakeForm::query()->count(), VoiceNote::query()->count()])->toBe([0, 0])->and(($this->words)())->toBe([])->and(AiJob::query()->count())->toBe($jobs);
});
