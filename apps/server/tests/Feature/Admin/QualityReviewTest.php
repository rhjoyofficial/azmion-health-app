<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Actions\Quality\DrawSample;
use App\Modules\Admin\Actions\Quality\FinishReview;
use App\Modules\Admin\Jobs\DrawSampleJob;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RecordingPagesContract;

uses(RefreshDatabase::class);

/* plan-WP-16 decision 38: one consult in twenty is judged, evenly over the doctors, never by the doctor of it. */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-16 01:00', 'Asia/Dhaka'));
    $this->seed(SettingDefinitionSeeder::class);
});

/** So many consults of one doctor that ended yesterday with a recording. */
function quality16_day(Doctor $doctor, int $count, string $at = '2027-01-15 18:00'): void
{
    $end = CarbonImmutable::parse($at, 'Asia/Dhaka')->utc();
    foreach (range(1, $count) as $i) {
        $slot = Slot::factory()->create(['doctor_id' => $doctor->id, 'starts_at' => $end->subMinutes(30 * $i), 'ends_at' => $end->subMinutes(30 * $i - 15)]);
        $consult = Consult::factory()->inProgress()->create(['booking_id' => Booking::factory()->create(['slot_id' => $slot->id])->id, 'started_at' => $end->subMinutes(20)]);
        $consult->update(['status' => 'ended', 'ended_at' => $end]);
        Recording::factory()->create(['consult_id' => $consult->id, 'status' => 'ready', 'started_at' => $end->subMinutes(20), 'ended_at' => $end]);
    }
}

function quality16_share(int $bp): void
{
    MessageFixtures::setting('quality.sample_bp', $bp);
}

it('draws at least one, once for a day, and gives them out in turn', function (): void {
    $leads = [AccessFixtures::staff(['ML']), AccessFixtures::staff(['ML'])];
    [$one, $two] = [Doctor::factory()->create(), Doctor::factory()->create()];
    quality16_day($one, 9);
    quality16_day($two, 3);
    quality16_share(3000);
    app(DrawSample::class)->handle(CarbonImmutable::now()->subDay());
    app(DrawSample::class)->handle(CarbonImmutable::now()->subDay());

    $drawn = QualityReview::query()->get();
    $of = Consult::query()->whereIn('id', $drawn->pluck('consult_id'))->pluck('doctor_id')->countBy();
    // 30 of 100 of twelve are 3.6, so four; two of each doctor, though one had three times as many.
    expect($drawn)->toHaveCount(4)->and($of->all())->toEqualCanonicalizing([$one->id => 2, $two->id => 2])
        ->and($drawn->countBy('reviewer_id')->all())->toEqualCanonicalizing([$leads[0]->id => 2, $leads[1]->id => 2])
        ->and($drawn->pluck('sample_batch')->unique()->all())->toBe(['2027-01-15'])->and($drawn->first()->criteria)->toHaveCount(5);
});

it('waits for a medical lead, and draws the day afterwards', function (): void {
    quality16_day(Doctor::factory()->create(), 1);
    dispatch_sync(new DrawSampleJob);
    expect(QualityReview::query()->count())->toBe(0);

    $this->travel(2)->days();
    AccessFixtures::staff(['ML']);
    dispatch_sync(new DrawSampleJob);
    expect(QualityReview::query()->sole()->sample_batch)->toBe('2027-01-15');
});

it('never gives a consult to its own doctor, and draws nothing when it is switched off', function (): void {
    $lead = AccessFixtures::staff(['ML']);
    $doctor = Doctor::factory()->create();
    quality16_sameNumber($lead, User::query()->findOrFail($doctor->user_id));
    quality16_day($doctor, 2);
    app(DrawSample::class)->handle(CarbonImmutable::now()->subDay());
    expect(QualityReview::query()->count())->toBe(0);

    quality16_day(Doctor::factory()->create(), 2);
    quality16_share(0);
    app(DrawSample::class)->handle(CarbonImmutable::now()->subDay());
    expect(QualityReview::query()->count())->toBe(0);
});

/** The medical lead is this human too, with another login: the same phone number. */
function quality16_sameNumber(User $lead, User $atHome): void
{
    // A login of a factory has no number yet.
    if ($atHome->refresh()->phone_hash === null) {
        $made = User::factory()->withPhone()->make();
        $atHome->forceFill(['phone_enc' => $made->phone_enc, 'phone_hash' => $made->phone_hash])->save();
    }
    DB::statement('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p WHERE p.id = ? AND users.id = ?', [$atHome->id, $lead->id]);
}

/** The lead has come to the side of the patient of this review. */
function quality16_joins(User $lead, QualityReview $review): void
{
    $person = Person::query()->findOrFail(Consult::query()->findOrFail($review->consult_id)->person_id);
    quality16_sameNumber($lead, $person->user_id === null ? BookingFixtures::caregiver($person, ['consults'], null, User::factory()->create()) : User::query()->findOrFail($person->user_id));
}

it('gives no consult to somebody of the side of its patient, nor to one who was in the room', function (string $why): void {
    [$own, $other] = [AccessFixtures::staff(['ML']), AccessFixtures::staff(['ML'])];
    quality16_day(Doctor::factory()->create(), 1);
    $consult = Consult::query()->sole();
    if ($why === 'side') {
        quality16_sameNumber($own, User::query()->findOrFail(Person::query()->findOrFail($consult->person_id)->user_id));
    } else {
        CallParticipant::factory()->create(['call_session_id' => CallSession::factory()->create(['consult_id' => $consult->id])->id, 'user_id' => $own->id, 'role' => 'guardian']);
    }
    app(DrawSample::class)->handle(CarbonImmutable::now()->subDay());
    expect(QualityReview::query()->sole()->reviewer_id)->toBe($other->id);
})->with(['side', 'room']);

it('takes no points from a lead who has come to one of the sides since, and gives the review to another', function (): void {
    [$lead, $other] = [AccessFixtures::staff(['ML']), AccessFixtures::staff(['ML'])];
    $review = QualityReview::factory()->create(['reviewer_id' => $lead->id, 'criteria' => ['one']]);
    quality16_joins($lead, $review);
    expect(fn () => app(FinishReview::class)->handle($lead, $review->id, ['one' => 'yes'], null))->toThrow(ReviewRefused::class, 'own_review')
        ->and($review->refresh()->only(['reviewer_id', 'status', 'total_score']))->toBe(['reviewer_id' => $other->id, 'status' => 'assigned', 'total_score' => null])
        ->and(DB::table('audit_logs')->where('action', 'quality_review.passed_on')->count())->toBe(1);
    expect(app(FinishReview::class)->handle($other, $review->id, ['one' => 'yes'], null)->status)->toBe('done');
});

it('leaves a review open that nobody may judge, says so on the page, and gives it out as soon as somebody may', function (): void {
    $lead = AccessFixtures::staff(['ML']);
    $review = QualityReview::factory()->create(['reviewer_id' => $lead->id]);
    quality16_joins($lead, $review);
    dispatch_sync(new DrawSampleJob);
    expect($review->refresh()->only(['reviewer_id', 'status']))->toBe(['reviewer_id' => null, 'status' => 'assigned']);
    $this->seed(PermissionCatalogueSeeder::class);
    OfficeFixtures::signIn($lead, Surface::Admin);
    expect(RecordingPagesContract::page('/admin/quality-reviews')[2])->toMatchArray(['withoutLead' => 1, 'hasLeads' => true]);

    $next = AccessFixtures::staff(['ML']);
    app()->forgetScopedInstances();
    dispatch_sync(new DrawSampleJob);
    expect($review->refresh()->reviewer_id)->toBe($next->id)->and($review->assigned_at->equalTo(CarbonImmutable::now()))->toBeTrue();
});

it('counts the points, once, and only for whom it was given to', function (array $answers, int $points): void {
    $lead = AccessFixtures::staff(['ML']);
    $questions = array_map(fn (int $i): string => "question {$i}", array_keys($answers));
    $review = QualityReview::factory()->create(['reviewer_id' => $lead->id, 'criteria' => $questions]);
    $finish = fn ($who, array $scores) => app(FinishReview::class)->handle($who, $review->id, $scores, 'Listened well.');
    $scores = array_combine($questions, $answers);

    expect(fn () => $finish(AccessFixtures::staff(['ML']), $scores))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $finish($lead, array_slice($scores, 1)))->toThrow(ReviewRefused::class, 'questions_missing')
        ->and(fn () => $finish($lead, [...$scores, 'one more' => 'yes']))->toThrow(ReviewRefused::class, 'questions_missing');
    $done = $finish($lead, $scores);
    expect($done->total_score)->toBe($points)->and($done->status)->toBe('done')
        ->and(fn () => $finish($lead, $scores))->toThrow(ReviewRefused::class, 'already_done');
})->with([
    'all' => [['yes', 'yes'], 100],
    'none' => [['no', 'no'], 0],
    'a third, rounded' => [['yes', 'no', 'no'], 33],
    'two thirds, rounded' => [['yes', 'partly', 'partly'], 67],
]);
