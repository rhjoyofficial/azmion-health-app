<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Admin\Actions\Quality\DrawSample;
use App\Modules\Admin\Actions\Quality\FinishReview;
use App\Modules\Admin\Jobs\DrawSampleJob;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AccessFixtures;

uses(RefreshDatabase::class);

/* plan-WP-16 decision 38: one consult in twenty is judged, evenly over the doctors, never by the doctor of it. */

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2027-01-16 01:00', 'Asia/Dhaka')));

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
    app(SettingsService::class)->set('quality.sample_bp', $bp, SettingScope::global(), 'For this test');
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
    quality16_day(Doctor::factory()->create(['user_id' => $lead->id]), 2);
    app(DrawSample::class)->handle(CarbonImmutable::now()->subDay());
    expect(QualityReview::query()->count())->toBe(0);

    quality16_day(Doctor::factory()->create(), 2);
    quality16_share(0);
    app(DrawSample::class)->handle(CarbonImmutable::now()->subDay());
    expect(QualityReview::query()->count())->toBe(0);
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
