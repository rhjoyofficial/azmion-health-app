<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\ReviewReasons;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\RatingFixtures;
use Tests\Support\SupportFixtures;

/*
 * Reading reviews before anybody else does (plan-WP-15 decision 36, T19 and T20), by real requests of our people.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->office = SupportFixtures::staff();
    $this->admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
});

/** @return list<array<string, mixed>> */
function wp15cDesk(User $staff, string $query = ''): array
{
    return SupportFixtures::page($staff, "/admin/reviews{$query}")['list']['data'];
}

it('publishes the words that were kept, never words from a form', function (): void {
    $review = RatingFixtures::waiting(2);
    SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/publish", ['comment' => 'Best doctor ever', 'words' => 'Best doctor ever', 'rating' => 5])->assertSessionHasNoErrors();

    expect($review->refresh()->only(['status', 'rating', 'comment', 'words_left_out', 'moderated_by']))
        ->toBe(['status' => 'approved', 'rating' => 2, 'comment' => 'Clear advice and on time.', 'words_left_out' => null, 'moderated_by' => $this->office->id])
        ->and(AccessFixtures::audits('support.review_published'))->toHaveCount(1);
    SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/publish")->assertSessionHasErrors('form');
});

it('keeps the stars when the words are at fault, and says why', function (string $why): void {
    $review = RatingFixtures::waiting(1);
    SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/publish-stars", ['reason' => $why])->assertSessionHasNoErrors();

    expect($review->refresh()->only(['status', 'rating', 'comment', 'words_left_out']))->toBe(['status' => 'approved', 'rating' => 1, 'comment' => null, 'words_left_out' => $why]);
})->with(ReviewReasons::WORDS_LEFT_OUT);

it('knows no reason like "few stars", and mixes no fault of the words with one of the whole', function (string $way, string $reason): void {
    $review = RatingFixtures::waiting(1);
    SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/{$way}", ['reason' => $reason])->assertSessionHasErrors('reason');
    expect($review->refresh()->status)->toBe('pending');
})->with([['refuse', 'few_stars'], ['refuse', ''], ['refuse', 'health_detail'], ['refuse', 'insult'], ['publish-stars', 'advertising'], ['publish-stars', '']]);

it('refuses one, takes one down and lets a mistake be put right', function (): void {
    $review = RatingFixtures::waiting(1);
    SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/take-down", ['reason' => 'not_genuine'])->assertSessionHasErrors('form');
    SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/refuse", ['reason' => 'not_genuine'])->assertSessionHasNoErrors();
    expect($review->refresh()->only(['status', 'reject_reason', 'taken_down_at', 'comment']))->toBe(['status' => 'rejected', 'reject_reason' => 'not_genuine', 'taken_down_at' => null, 'comment' => null]);

    SupportFixtures::post($this->admin, "/admin/reviews/{$review->id}/publish")->assertSessionHasNoErrors();
    expect($review->refresh()->only(['status', 'reject_reason', 'comment']))->toBe(['status' => 'approved', 'reject_reason' => null, 'comment' => 'Clear advice and on time.']);

    SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/refuse", ['reason' => 'advertising'])->assertSessionHasErrors('form');
    SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/take-down", ['reason' => 'names_somebody'])->assertSessionHasNoErrors();
    expect($review->refresh()->only(['status', 'comment']))->toBe(['status' => 'rejected', 'comment' => null])->and($review->taken_down_at)->not->toBeNull()
        ->and(array_column(wp15cDesk($this->office, '?filter[state]=taken_down'), 'id'))->toBe([$review->id])
        ->and(wp15cDesk($this->office, '?filter[state]=refused'))->toBe([]);
});

it('shows what waits, the oldest first, with what to look at twice, and names no patient', function (): void {
    $patient = SupportFixtures::patient();
    [$consult] = RatingFixtures::consult($patient);
    $young = Review::factory()->create(['consult_id' => $consult->id, 'author_user_id' => $patient->id, 'comment_enc' => 'I had chest pain. Call ০১৭১১-০০০০০০.', 'rating' => 1]);
    $old = Review::factory()->create(['created_at' => $this->clock->now()->subDays(8), 'comment_enc' => null]);

    $rows = wp15cDesk($this->office);
    expect(array_column($rows, 'id'))->toBe([$old->id, $young->id])
        ->and(array_column($rows, 'isLate'))->toBe([true, false])
        ->and($rows[1]['marks'])->toBe(['danger', 'number'])
        ->and($rows[0]['marks'])->toBe([])
        ->and(json_encode($rows))->not->toContain('Rahima')->not->toContain($patient->id)
        ->and(array_column(wp15cDesk($this->office, '?filter[stars]=1'), 'id'))->toBe([$young->id]);
    SupportFixtures::get($this->office, '/admin/reviews?filter[state]=nonsense')->assertRedirect()->assertSessionHasErrors('list');
});

it('says in the numbers of the admins what waits and who refused what, and to nobody else', function (): void {
    Review::factory()->create(['rating' => 1, 'created_at' => $this->clock->now()->subDays(12)]);
    foreach ([1, 1, 5] as $stars) {
        SupportFixtures::post($this->office, '/admin/reviews/'.RatingFixtures::waiting($stars)->id.'/'.($stars === 1 ? 'refuse' : 'publish'), ['reason' => 'not_genuine']);
    }

    expect(SupportFixtures::page($this->office, '/admin/reviews')['numbers'])->toBeNull();
    $numbers = SupportFixtures::page($this->admin, '/admin/reviews')['numbers'];
    expect($numbers['byStars'][0])->toMatchArray(['stars' => 1, 'waiting' => 1, 'oldest' => 12, 'refused' => 2, 'published' => 0])
        ->and($numbers['byStars'][4])->toMatchArray(['stars' => 5, 'waiting' => 0, 'oldest' => null, 'refused' => 0, 'published' => 1])
        ->and($numbers['byStaff'])->toBe([['name' => 'Nadia Office', 'published' => 1, 'stars_only' => 0, 'refused' => 2, 'taken_down' => 0]]);
});

it('hides one from its author and from its doctor, also with a staff login on the same number', function (string $party): void {
    $review = RatingFixtures::waiting(1);
    $of = $party === 'author' ? $review->author_user_id : DB::table('doctors')->where('id', $review->doctor_id)->value('user_id');
    RatingFixtures::sameNumber((string) $of, $this->office->id);

    expect(wp15cDesk($this->office))->toBe([]);
    foreach (['publish', 'publish-stars', 'refuse'] as $way) {
        SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/{$way}", ['reason' => $way === 'refuse' ? 'not_genuine' : 'insult'])->assertNotFound();
    }
    expect($review->refresh()->status)->toBe('pending')->and(wp15cDesk($this->admin))->toHaveCount(1);
})->with(['author', 'doctor']);

it('is closed for everybody without the right', function (array $roles): void {
    $staff = SupportFixtures::staff($roles, 'Somebody');
    SupportFixtures::get($staff, '/admin/reviews')->assertForbidden();
    SupportFixtures::post($staff, '/admin/reviews/'.RatingFixtures::waiting()->id.'/publish')->assertForbidden();
})->with([[['ML']], [['FIN']], [['CE']]]);

it('says so when the author has taken it back meanwhile', function (): void {
    $review = RatingFixtures::waiting();
    $review->forceFill(['status' => 'withdrawn', 'comment_enc' => null])->save();

    SupportFixtures::post($this->office, "/admin/reviews/{$review->id}/publish")->assertSessionHasErrors('form');
    expect(wp15cDesk($this->office))->toBe([]);
});

it('lets operations and the medical lead read a note of a doctor once it was let through', function (): void {
    $note = Review::factory()->byDoctor()->create(['comment_enc' => 'The line broke three times.']);
    $lead = SupportFixtures::staff(['ML'], 'Dr. Lead');
    $notes = fn (User $staff): array => array_column(SupportFixtures::page($staff, '/admin/consult-notes')['list']['data'], 'words');
    expect(array_column(wp15cDesk($this->office, '?filter[side]=doctor'), 'id'))->toBe([$note->id])->and(wp15cDesk($this->office))->toBe([])->and($notes($lead))->toBe([]);

    SupportFixtures::post($this->office, "/admin/reviews/{$note->id}/publish-stars", ['reason' => 'insult'])->assertSessionHasErrors('form');
    SupportFixtures::post($this->office, "/admin/reviews/{$note->id}/publish")->assertSessionHasNoErrors();
    expect($note->refresh()->comment)->toBeNull()->and($notes($lead))->toBe(['The line broke three times.'])->and($notes($this->office))->toBe(['The line broke three times.']);
    SupportFixtures::get(SupportFixtures::staff(['FIN'], 'Farid Finance'), '/admin/consult-notes')->assertForbidden();
});
