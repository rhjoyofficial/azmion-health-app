<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\ReviewSide;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RatingFixtures;
use Tests\Support\SupportFixtures;

/*
 * Giving a review and taking it back (plan-WP-15 decisions 35 and 39, T18), and the doctor's own note (decision 37), by real requests.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    [$this->consult, $this->doctor] = RatingFixtures::consult($this->patient);
    $this->url = "/app/consults/{$this->consult->id}/review";
});

function wp15cPerson(User $user): Person
{
    return Person::query()->where('user_id', $user->id)->sole();
}

it('takes stars and words once, seals the words and shows them to nobody', function (): void {
    expect(SupportFixtures::page($this->patient, $this->url)['consult'])->toMatchArray(['canGive' => true, 'why' => null, 'review' => null]);
    SupportFixtures::post($this->patient, $this->url, ['stars' => 2, 'words' => '  The doctor was late.  '])->assertRedirect(url($this->url))->assertSessionHasNoErrors();

    $review = Review::query()->sole();
    expect($review->only(['consult_id', 'author_user_id', 'author_side', 'rating', 'comment_enc', 'comment', 'status', 'doctor_id']))->toBe([
        'consult_id' => $this->consult->id, 'author_user_id' => $this->patient->id, 'author_side' => 'patient', 'rating' => 2, 'comment_enc' => 'The doctor was late.',
        'comment' => null, 'status' => 'pending', 'doctor_id' => $this->consult->doctor_id,
    ])->and(DB::table('reviews')->value('comment_enc'))->not->toContain('late')
        ->and(AccessFixtures::audits('support.review_given'))->toHaveCount(1)
        ->and(DB::table('audit_logs')->whereRaw("concat(before, after, reason) LIKE '%late%'")->count())->toBe(0);

    // One or two stars: nobody answers a review, so the way to a complaint stands beside it.
    expect(SupportFixtures::page($this->patient, $this->url)['consult'])->toMatchArray(['canGive' => false, 'why' => null])
        ->and(SupportFixtures::page($this->patient, $this->url)['consult']['review'])->toMatchArray(['state' => 'waiting', 'stars' => 2, 'isOwn' => true, 'words' => 'The doctor was late.', 'offersComplaint' => true]);
    SupportFixtures::post($this->patient, $this->url, ['stars' => 5])->assertSessionHasErrors('form');
    expect(Review::query()->count())->toBe(1);
});

it('takes stars alone, and nothing that is no star', function (): void {
    foreach ([[], ['stars' => 0], ['stars' => 6], ['stars' => 'many']] as $wrong) {
        SupportFixtures::post($this->patient, $this->url, $wrong)->assertSessionHasErrors('stars');
    }
    SupportFixtures::post($this->patient, $this->url, ['stars' => 5, 'words' => str_repeat('a', 1001)])->assertSessionHasErrors('words');
    SupportFixtures::post($this->patient, $this->url, ['stars' => 5, 'words' => '   '])->assertSessionHasNoErrors();
    expect(Review::query()->sole()->comment_enc)->toBeNull();
});

it('says why a consult cannot be reviewed', function (Closure $because, string $why): void {
    $because($this->consult->id);

    expect(SupportFixtures::page($this->patient, $this->url)['consult'])->toMatchArray(['canGive' => false, 'why' => $why, 'until' => null]);
    SupportFixtures::post($this->patient, $this->url, ['stars' => 5])->assertSessionHasErrors('form');
    expect(Review::query()->count())->toBe(0);
})->with([
    'the doctor could not complete it' => [fn (string $id) => DB::table('consults')->where('id', $id)->update(['close_kind' => 'unable_to_complete', 'service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound']), 'review_not_held'],
    'it is 30 days old' => [fn (string $id) => test()->clock->advance(ReviewSide::DAYS.' days'), 'review_too_late'],
]);

it('is not there for anybody but the own login and a manager of the family', function (): void {
    $person = wp15cPerson($this->patient);
    $strangers = [SupportFixtures::patient('Karim Uddin'), BookingFixtures::caregiver($person, ['bookings']), MyBookingFixtures::reader($person)];
    foreach ($strangers as $stranger) {
        SupportFixtures::get($stranger, $this->url)->assertNotFound();
        SupportFixtures::post($stranger, $this->url, ['stars' => 1])->assertNotFound();
        test()->flushHeaders()->delete($this->url, [], ['X-Inertia' => 'true'])->assertNotFound();
    }
    expect(Review::query()->count())->toBe(0);
});

it('lets a parent give one for a child, and a second manager only see that there is one', function (): void {
    $group = PeopleFixtures::group(wp15cPerson($this->patient));
    $child = PeopleFixtures::dependant($group);
    $other = SupportFixtures::patient('Selim Reza');
    PeopleFixtures::adult($group, wp15cPerson($other));
    [$consult] = RatingFixtures::consult($this->patient, personId: $child->id);
    $url = "/app/consults/{$consult->id}/review";

    SupportFixtures::post($this->patient, $url, ['stars' => 4, 'words' => 'Kind to my daughter.'])->assertSessionHasNoErrors();
    expect(SupportFixtures::page($other, $url)['consult']['review'])->toMatchArray(['stars' => 4, 'isOwn' => false, 'words' => null]);
});

it('never takes one of the doctor, also not from a patient login on the same number', function (): void {
    RatingFixtures::sameNumber($this->patient->id, $this->doctor->id);

    expect(SupportFixtures::page($this->patient, $this->url)['consult'])->toMatchArray(['canGive' => false, 'why' => 'review_own']);
    SupportFixtures::post($this->patient, $this->url, ['stars' => 5])->assertSessionHasErrors('form');
});

it('takes one back for good, at any time, with its words', function (): void {
    SupportFixtures::post($this->patient, $this->url, ['stars' => 5, 'words' => 'Clear advice.']);
    Review::query()->sole()->forceFill(['status' => 'approved', 'moderated_by' => SupportFixtures::staff()->id, 'moderated_at' => now(), 'comment' => 'Clear advice.'])->save();
    $this->clock->advance('60 days');

    foreach ([1, 2] as $press) {
        SupportFixtures::in($this->patient);
        test()->flushHeaders()->delete($this->url, [], ['X-Inertia' => 'true'])->assertRedirect(url($this->url));
    }

    expect(Review::query()->sole()->only(['status', 'comment', 'comment_enc', 'rating']))->toBe(['status' => 'withdrawn', 'comment' => null, 'comment_enc' => null, 'rating' => 5])
        ->and(AccessFixtures::audits('support.review_taken_back'))->toHaveCount(1)
        ->and(SupportFixtures::page($this->patient, $this->url)['consult']['review'])->toMatchArray(['state' => 'taken_back', 'words' => null, 'offersComplaint' => false]);
    SupportFixtures::post($this->patient, $this->url, ['stars' => 1])->assertSessionHasErrors('form');
});

it('lets nobody but its author take it back, also not another manager of the same child', function (): void {
    $group = PeopleFixtures::group(wp15cPerson($this->patient));
    $child = PeopleFixtures::dependant($group);
    $other = SupportFixtures::patient('Selim Reza');
    PeopleFixtures::adult($group, wp15cPerson($other));
    [$consult] = RatingFixtures::consult($this->patient, personId: $child->id);
    $url = "/app/consults/{$consult->id}/review";
    SupportFixtures::post($this->patient, $url, ['stars' => 4, 'words' => 'Kind to my daughter.'])->assertSessionHasNoErrors();
    $kept = Review::query()->sole()->getAttributes();

    SupportFixtures::get($other, $url)->assertOk();
    test()->flushHeaders()->delete($url, [], ['X-Inertia' => 'true'])->assertNotFound();
    $token = FlowsFixtures::bareToken($other, ['app:patient']);
    PeopleFixtures::api('DELETE', "/api/v1/consults/{$consult->id}/reviews", [], ['Authorization' => "Bearer {$token}"])->assertNotFound();

    expect(Review::query()->sole()->getAttributes())->toBe($kept)->and(AccessFixtures::audits('support.review_taken_back'))->toBe([]);
});

it('lets whoever wrote it take it back after they may not act for the person any more', function (): void {
    $group = PeopleFixtures::group(wp15cPerson($this->patient));
    $other = SupportFixtures::patient('Selim Reza');
    PeopleFixtures::adult($group, wp15cPerson($other));
    $child = PeopleFixtures::dependant($group);
    [$consult] = RatingFixtures::consult($this->patient, personId: $child->id);
    $url = "/app/consults/{$consult->id}/review";
    SupportFixtures::post($other, $url, ['stars' => 3])->assertSessionHasNoErrors();
    DB::table('family_members')->where('person_id', wp15cPerson($other)->id)->update(['can_manage_dependants' => false]);

    SupportFixtures::get($other, $url)->assertOk();
    SupportFixtures::in($other);
    test()->flushHeaders()->delete($url, [], ['X-Inertia' => 'true'])->assertRedirect();
    expect(Review::query()->sole()->status)->toBe('withdrawn');
});

it('leads there from the page of the booking, only while it means something', function (): void {
    $page = fn (User $user): ?string => SupportFixtures::page($user, '/app/people/'.wp15cPerson($this->patient)->id."/bookings/{$this->consult->booking_id}")['own']['reviewUrl'];
    expect($page($this->patient))->toBe($this->url)
        ->and($page(BookingFixtures::caregiver(wp15cPerson($this->patient), ['bookings'])))->toBeNull();

    $this->clock->advance(ReviewSide::DAYS.' days');
    expect($page($this->patient))->toBeNull();
    Review::factory()->create(['consult_id' => $this->consult->id, 'author_user_id' => $this->patient->id]);
    expect($page($this->patient))->toBe($this->url);
});

describe('the note of the doctor (decision 37)', function (): void {
    it('is given once, without stars, and never reaches the patient', function (): void {
        $url = "/console/consults/{$this->consult->id}/feedback";
        $page = fn (): ?array => SupportFixtures::page($this->doctor, "/console/bookings/{$this->consult->booking_id}")['note'];
        expect($page())->toBe(['isSent' => false, 'url' => $url]);
        SupportFixtures::post($this->doctor, $url, ['body' => ' '])->assertSessionHasErrors('body');
        SupportFixtures::post($this->doctor, $url, ['body' => 'The line broke three times.'])->assertSessionHasNoErrors();
        SupportFixtures::post($this->doctor, $url, ['body' => 'Once more.'])->assertSessionHasErrors('form');

        expect($page())->toBe(['isSent' => true, 'url' => $url])
            ->and(Review::query()->sole()->only(['author_side', 'rating', 'comment_enc', 'comment', 'status']))
            ->toBe(['author_side' => 'doctor', 'rating' => null, 'comment_enc' => 'The line broke three times.', 'comment' => null, 'status' => 'pending'])
            ->and(json_encode(SupportFixtures::page($this->patient, $this->url)))->not->toContain('three times')
            ->and(SupportFixtures::page($this->patient, $this->url)['consult']['canGive'])->toBeTrue();
    });

    it('is not there for another doctor', function (): void {
        [, $other] = RatingFixtures::consult(SupportFixtures::patient('Karim Uddin'));
        SupportFixtures::post($other, "/console/consults/{$this->consult->id}/feedback", ['body' => 'Not mine'])->assertNotFound();
        expect(Booking::query()->whereKey($this->consult->booking_id)->exists())->toBeTrue()->and(Review::query()->count())->toBe(0);
    });
});
