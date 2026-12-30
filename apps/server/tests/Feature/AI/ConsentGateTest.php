<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Jobs\DropAiTaskJob;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\AI\Work\BriefWork;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AiServiceFake;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * THREE HAVE TO WANT IT (plan-WP-20 decision 9, CR-07): the switch of the office, the patient, the doctor. Each is asked when the task
 * is made, when it is sent, and while its answer is stored. And a no takes away what was made.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    $this->ai = VisitAiFixtures::service();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->booking = VisitAiFixtures::visit($this->user, $this->person->id, $this->doctor->id);
    $this->consultId = VisitAiFixtures::consult($this->booking);
    $this->clock->advance('135 minutes');
    app()->forgetScopedInstances();
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** Somebody does not want it any more. */
function aiGateNo(string $who): void
{
    $test = test();
    match ($who) {
        'the office' => AiServiceFake::setting('doctor.brief', false),
        'the patient' => app(SetAiListening::class)->handle($test->user, $test->person->id, false),
        'the consult' => Consult::query()->whereKey($test->consultId)->update(['ai_listening_allowed' => false]),
        'the doctor' => DoctorConsentRecord::factory()->create(['doctor_id' => $test->doctor->id, 'action' => 'withdrawn']),
    };
}

function aiGateAsk(): AiJob
{
    return app(AskAi::class)->handle(AiKind::PreVisitBrief, BriefWork::SWITCH, test()->consultId) ?? throw new LogicException('nothing was asked');
}

dataset('who says no', [['the office', 'switch_off'], ['the patient', 'person_said_no'], ['the consult', 'person_said_no'], ['the doctor', 'doctor_has_not_agreed']]);

it('writes a task down as switched off and calls nobody', function (string $who, string $code): void {
    aiGateNo($who);
    VisitAiFixtures::writes($this->booking);
    $job = AiJob::query()->sole();

    expect([$job->status, $job->error, $job->runs])->toBe(['switched_off', $code, 0])->and($this->ai->calls)->toBe([])
        ->and(DB::table('ai_usage_days')->count())->toBe(0)->and(AiDraft::query()->count())->toBe(0);
})->with('who says no');

it('sends nothing when the no came after the asking', function (string $who, string $code): void {
    Queue::fake();
    VisitAiFixtures::writes($this->booking);
    $job = aiGateAsk();
    aiGateNo($who);

    expect(app(RunTask::class)->step($job->id))->toBeFalse()->and([$job->refresh()->status, $job->error])->toBe(['switched_off', $code])->and($this->ai->calls)->toBe([]);
})->with('who says no');

it('keeps nothing when the no came while the service wrote, and lets the service forget it', function (string $who, string $code): void {
    $this->ai->meanwhile = fn () => aiGateNo($who);
    VisitAiFixtures::writes($this->booking);
    $job = AiJob::query()->sole();

    expect([$job->status, $job->error])->toBe(['switched_off', $code])->and(AiDraft::query()->count())->toBe(0)->and($this->ai->deleted)->toContain($job->id)
        ->and($this->ai->tasks)->toBe([]);
})->with('who says no');

it('takes the words of an open consult away at once when the patient says no, and tells the service', function (): void {
    VisitAiFixtures::speaks($this->booking);
    VisitAiFixtures::writes($this->booking);
    $segment = TranscriptSegment::factory()->create(['call_participant_id' => CallParticipant::factory()->create([
        'call_session_id' => CallSession::factory()->create(['consult_id' => $this->consultId])->id,
    ])->id]);
    $this->ai->running = 99;
    VisitAiFixtures::writes($this->booking, ['q1' => 'Other words']);
    $open = AiJob::query()->where('status', 'running')->sole();
    app()->forgetScopedInstances();
    aiGateNo('the patient');

    expect(AiDraft::query()->pluck('status')->unique()->all())->toBe(['discarded'])->and(AiDraft::query()->whereNotNull('content_enc')->count())->toBe(0)
        ->and(AiDraftItem::query()->count())->toBe(0)->and(TranscriptSegment::query()->whereKey($segment->id)->exists())->toBeFalse()
        ->and([$open->refresh()->status, $open->error])->toBe(['switched_off', 'person_said_no'])->and($this->ai->deleted)->toContain($open->id);

    OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);
    expect(OfficeFixtures::props("/console/bookings/{$this->booking->id}")['ai'])->toMatchArray(['state' => 'off', 'lines' => [], 'voice' => []]);
});

it('leaves a consult that is closed as it is', function (): void {
    VisitAiFixtures::writes($this->booking);
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('consults')->where('id', $this->consultId)->update([
        'status' => 'closed', 'close_kind' => 'signed', 'closed_by' => $this->doctor->user_id, 'closed_at' => $this->clock->now(), 'checklist_done_at' => $this->clock->now(),
        'consent_record_id' => DB::table('consent_records')->where('person_id', $this->person->id)->value('id'),
    ]);
    DB::statement('SET LOCAL session_replication_role = origin');
    app()->forgetScopedInstances();
    aiGateNo('the patient');

    expect(VisitAiFixtures::brief($this->booking)?->content_enc)->not->toBeNull();
});

it('never lets the patient wait for the service or see its trouble', function (): void {
    $this->ai->running = 99;
    VisitAiFixtures::writes($this->booking);
    Queue::fake();
    app()->forgetScopedInstances();
    aiGateNo('the patient');

    Queue::assertPushed(DropAiTaskJob::class, fn (DropAiTaskJob $drop): bool => $drop->aiJobId === AiJob::query()->sole()->id);
    expect(array_count_values($this->ai->said())['DELETE /v1/jobs'] ?? 0)->toBe(0);
});
