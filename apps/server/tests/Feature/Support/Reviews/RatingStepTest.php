<?php

declare(strict_types=1);

use App\Modules\Support\Actions\Reviews\PublicReviews;
use App\Modules\Support\Jobs\CountReviewsJob;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\RatingOf;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\RatingFixtures;
use Tests\Support\SiteFixturesDoctors;
use Tests\Support\SupportFixtures;

/*
 * The public number of a doctor (plan-WP-15 decision 38, T19): it moves once a month and only by three or more, so nobody can read one
 * star from it, and nothing at all is shown while ratings are off or there are too few.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot('2027-01-15 06:00:00');
    $this->office = SupportFixtures::staff();
    $this->doctor = CalendarFixtures::doctor();
    MessageFixtures::setting('reviews.ratings_enabled', true);
});

function wp15cCount(): void
{
    app()->forgetScopedInstances();
    app()->call([new CountReviewsJob, 'handle']);
}

/** @return list<string> the reviews that are in a public number now */
function wp15cCounted(): array
{
    return array_values(Review::query()->whereNotNull('counted_at')->orderBy('id')->pluck('id')->all());
}

/** @return array{reviews: int, stars: int}|null */
function wp15cSum(string $doctor): ?array
{
    $row = DB::table('doctor_ratings')->where('doctor_id', $doctor)->first(['reviews', 'stars']);

    return $row === null ? null : (array) $row;
}

/** @return array{average: string, reviews: int, words: list<string>}|null */
function wp15cShown(string $doctor): ?array
{
    app()->forgetScopedInstances();

    return app(PublicReviews::class)->of($doctor);
}

it('teaches a doctor who reads it every day for 60 days only sums of three or more', function (): void {
    $seen = [];
    $last = ['reviews' => 0, 'stars' => 0];
    foreach (range(1, 60) as $day) {
        // One new review every second day, and now and then one goes.
        if ($day % 2 === 0) {
            RatingFixtures::published($this->office, $this->doctor, [1 + $day % 5]);
        }
        if ($day % 20 === 0) {
            Review::query()->where('status', 'approved')->orderBy('id')->firstOrFail()->update(['status' => 'withdrawn', 'comment' => null, 'comment_enc' => null, 'words_left_out' => null]);
        }
        $this->clock->advance('1 day');
        // As the schedule does on the first, and as somebody would who starts it by hand on any other day.
        $before = wp15cCounted();
        wp15cCount();
        $after = wp15cCounted();
        $now = wp15cSum($this->doctor) ?? ['reviews' => 0, 'stars' => 0];
        if ($now !== $last) {
            $seen[] = [$this->clock->now()->format('Y-m'), count(array_diff($after, $before)) + count(array_diff($before, $after))];
            $last = $now;
        }
    }

    // One that was taken back after the last step stays in the number until the next one: else the doctor would see it go.
    expect($seen)->not->toBe([])->and(array_unique(array_column($seen, 0)))->toHaveCount(count($seen))
        ->and(min(array_column($seen, 1)))->toBeGreaterThanOrEqual(3)
        ->and($last['reviews'])->toBe(count(wp15cCounted()));
});

it('waits until three have come, and shows the number and the words with the same step', function (): void {
    RatingFixtures::published($this->office, $this->doctor, [5, 4, 5, 4, 3], 'Clear advice.');
    expect(wp15cShown($this->doctor))->toBeNull();
    wp15cCount();
    expect(wp15cSum($this->doctor))->toBe(['reviews' => 5, 'stars' => 21])->and(wp15cShown($this->doctor))->toBe(['average' => '4.2', 'reviews' => 5, 'words' => array_fill(0, 5, 'Clear advice.')]);

    $this->clock->advance('31 days');
    RatingFixtures::published($this->office, $this->doctor, [1, 1], 'Too short.');
    wp15cCount();
    expect(wp15cSum($this->doctor))->toBe(['reviews' => 5, 'stars' => 21])->and(wp15cShown($this->doctor)['words'])->not->toContain('Too short.');

    RatingFixtures::published($this->office, $this->doctor, [1]);
    wp15cCount();
    expect(wp15cSum($this->doctor))->toBe(['reviews' => 8, 'stars' => 24])->and(wp15cShown($this->doctor)['words'])->toContain('Too short.');
});

it('counts one that went as gone once, and one that was published again as come', function (): void {
    [$one, $two, $three] = RatingFixtures::published($this->office, $this->doctor, [1, 2, 3, 4, 5]);
    wp15cCount();
    $down = ['status' => 'rejected', 'reject_reason' => 'not_genuine', 'words_left_out' => null, 'taken_down_at' => now()];
    foreach ([$one, $two] as $gone) {
        $gone->update($down);
    }
    $this->clock->advance('31 days');
    wp15cCount();
    expect(wp15cSum($this->doctor))->toBe(['reviews' => 5, 'stars' => 15]);

    $three->update($down);
    wp15cCount();
    expect(wp15cSum($this->doctor))->toBe(['reviews' => 2, 'stars' => 9]);

    // One comes back and two are new: three together, and the two that went do not count a second time.
    $this->clock->advance('31 days');
    $three->update(['status' => 'approved', 'moderated_by' => $this->office->id, 'moderated_at' => now(), 'reject_reason' => null, 'taken_down_at' => null]);
    RatingFixtures::published($this->office, $this->doctor, [5]);
    wp15cCount();
    expect(wp15cSum($this->doctor))->toBe(['reviews' => 2, 'stars' => 9]);
    RatingFixtures::published($this->office, $this->doctor, [5]);
    wp15cCount();
    expect(wp15cSum($this->doctor))->toBe(['reviews' => 5, 'stars' => 22]);
});

it('shows nothing below five, and nothing at all while ratings are off', function (): void {
    RatingFixtures::published($this->office, $this->doctor, [5, 5, 5, 5]);
    wp15cCount();
    expect(wp15cSum($this->doctor))->toBe(['reviews' => 4, 'stars' => 20])->and(wp15cShown($this->doctor))->toBeNull();

    MessageFixtures::setting('reviews.min_to_show', 4);
    expect(wp15cShown($this->doctor))->toBe(['average' => '5.0', 'reviews' => 4, 'words' => []]);
    MessageFixtures::setting('reviews.ratings_enabled', false);
    expect(wp15cShown($this->doctor))->toBeNull();
});

it('drops the words at once when their author takes them back or their account is off', function (): void {
    $reviews = RatingFixtures::published($this->office, $this->doctor, [5, 5, 5, 5, 5], 'Clear advice.');
    wp15cCount();
    $reviews[0]->update(['status' => 'withdrawn', 'comment' => null, 'comment_enc' => null]);
    DB::table('users')->where('id', $reviews[1]->author_user_id)->update(['status' => 'closed', 'closed_at' => now()]);
    expect(wp15cShown($this->doctor))->toMatchArray(['reviews' => 5])->and(wp15cShown($this->doctor)['words'])->toHaveCount(3);

    DB::table('users')->where('id', $reviews[1]->author_user_id)->update(['status' => 'active', 'closed_at' => null]);
    expect(wp15cShown($this->doctor)['words'])->toHaveCount(4);
});

it('rounds the half up, the same on every machine', function (int $stars, int $reviews, string $average): void {
    expect(RatingOf::average($stars, $reviews))->toBe($average);
})->with([[17, 4, '4.3'], [21, 5, '4.2'], [13, 3, '4.3'], [14, 3, '4.7'], [5, 5, '1.0'], [25, 5, '5.0']]);

it('gives the page and the app the same, and a doctor nobody may see is a 404', function (): void {
    $directory = SiteFixturesDoctors::bind();
    $id = $directory->has('Rahima Khatun', ['id' => $this->doctor]);
    $hidden = $directory->has('Gone Away', public: false);
    $page = fn (): ?array => SiteFixturesDoctors::props($this->get("/en/doctors/{$id}")->assertOk())['reviews'];
    expect($page())->toBeNull();
    $this->getJson("/api/v1/doctors/{$id}/reviews")->assertOk()->assertExactJson(['data' => [], 'meta' => ['average' => null, 'reviews' => null]]);
    $this->getJson("/api/v1/doctors/{$hidden}/reviews")->assertNotFound();

    RatingFixtures::published($this->office, $this->doctor, [5, 4, 5, 4, 3], 'Clear advice.');
    wp15cCount();
    app()->forgetScopedInstances();
    expect($page())->toBe(['average' => '4.2', 'reviews' => 5, 'words' => array_fill(0, 5, 'Clear advice.')]);
    $this->getJson("/api/v1/doctors/{$id}/reviews")->assertOk()->assertJsonPath('meta', ['average' => '4.2', 'reviews' => 5])->assertJsonCount(5, 'data');
});
