<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Support\Actions\Reviews\GiveReview;
use App\Modules\Support\Actions\Reviews\PublishReview;
use App\Modules\Support\Actions\Reviews\TakeBackReview;
use App\Modules\Support\Jobs\CountReviewsJob;
use App\Modules\Support\Models\Review;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RacePair;
use Tests\Support\RatingFixtures;
use Tests\Support\SupportFixtures;

/*
 * The races of the reviews (plan-WP-15, N7), two connections that commit, both orders: whoever takes a review back wins, and none is
 * counted twice.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->patient, $this->office, $this->consult] = $this->pair->committed(function (): array {
        $patient = SupportFixtures::patient();

        return [$patient, SupportFixtures::staff(), RatingFixtures::consult($patient)[0]];
    });
});

afterEach(function (): void {
    $this->pair->committed(fn () => DB::table('doctor_ratings')->delete());
    $this->pair->down();
});

function wp15cRaceGiven(): string
{
    return test()->pair->committed(fn (): string => app(GiveReview::class)->handle(test()->patient, test()->consult->id, 5, 'Clear advice.')->id);
}

/** @return array<string, mixed> */
function wp15cRaceRow(string $id): array
{
    return test()->pair->on(fn (): array => (array) DB::table('reviews')->where('id', $id)->first(['status', 'comment', 'comment_enc']));
}

it('is taken back, whoever comes first: publishing or taking back', function (string $level, bool $publishFirst): void {
    $id = wp15cRaceGiven();
    $publish = fn () => app(PublishReview::class)->withWords($this->office, $id);
    $take = fn () => app(TakeBackReview::class)->handle($this->patient, $this->consult->id);
    $answer = $publishFirst ? $this->pair->raceThenAgain($level, $publish, $take) : $this->pair->raceThenAgain($level, $take, $publish);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => $publishFirst ? null : 'review_taken_back'])
        ->and(wp15cRaceRow($id))->toBe(['status' => 'withdrawn', 'comment' => null, 'comment_enc' => null]);
})->with(RacePair::LEVELS)->with(['publishing first' => true, 'taking back first' => false]);

it('takes one of two reviews of a consult that are given at once', function (string $level): void {
    $give = fn (int $stars) => fn (): int => app(GiveReview::class)->handle($this->patient, $this->consult->id, $stars, null)->rating;
    $answer = $this->pair->raceThenAgain($level, $give(5), $give(1));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'review_there'])->and($this->pair->on(fn (): int => Review::query()->sole()->rating))->toBe(5);
})->with(RacePair::LEVELS);

it('counts what is taken back in the same moment once and lets it go once', function (string $level, bool $countFirst): void {
    $id = wp15cRaceGiven();
    $this->pair->committed(function () use ($id): void {
        app(PublishReview::class)->withWords($this->office, $id);
        RatingFixtures::published($this->office, $this->consult->doctor_id, [4, 4, 4]);
    });
    $count = fn () => app()->call([new CountReviewsJob, 'handle']);
    $take = fn () => app(TakeBackReview::class)->handle($this->patient, $this->consult->id);
    $answer = $countFirst ? $this->pair->raceThenAgain($level, $count, $take) : $this->pair->raceThenAgain($level, $take, $count);
    $sum = fn (): array => $this->pair->on(fn (): array => (array) DB::table('doctor_ratings')->where('doctor_id', $this->consult->doctor_id)->first(['reviews', 'stars']));
    if (! $countFirst && $level === 'REPEATABLE READ') {
        // Inside the transaction of the pair the count cannot begin again by itself, as it does in the queue: it left nothing half done, and does its work once more.
        expect($sum())->toBe([]);
        $this->pair->on($count);
    }
    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and($sum())->toBe($countFirst ? ['reviews' => 4, 'stars' => 17] : ['reviews' => 3, 'stars' => 12]);

    // A month later two more have come: with the one that went that makes three, without it there is no step.
    $this->clock->advance('31 days');
    $this->pair->committed(function () use ($count): void {
        RatingFixtures::published($this->office, $this->consult->doctor_id, [5, 5]);
        $count();
    });
    expect($sum())->toBe($countFirst ? ['reviews' => 5, 'stars' => 22] : ['reviews' => 3, 'stars' => 12]);
})->with(RacePair::LEVELS)->with(['counting first' => true, 'taking back first' => false]);
