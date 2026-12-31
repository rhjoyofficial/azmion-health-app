<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Support\Jobs\AskForReviewsJob;
use App\Modules\Support\Jobs\LateReviewsJob;
use App\Modules\Support\Models\Review;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\ComplaintFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\RatingFixtures;
use Tests\Support\SupportFixtures;

/*
 * "How was your consult?" (plan-WP-15 decision 35) and the word to the admins about what waits too long (decision 36).
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
});

function wp15cAsk(): void
{
    app()->forgetScopedInstances();
    app()->call([new AskForReviewsJob, 'handle']);
}

function wp15cAsked(User $user): int
{
    return AccessFixtures::notices($user, AskForReviewsJob::NOTICE);
}

it('asks once, thirty minutes after the end, in the app alone', function (): void {
    [$consult] = RatingFixtures::consult($this->patient, 29);
    wp15cAsk();
    expect(wp15cAsked($this->patient))->toBe(0);
    $this->clock->advance('1 minute');
    wp15cAsk();
    wp15cAsk();
    expect(wp15cAsked($this->patient))->toBe(1)
        ->and(DB::table('message_logs')->where('template_key', AskForReviewsJob::NOTICE)->count())->toBe(0)
        ->and(NoticeFixtures::page($this->patient)['list']['data'][0]['href'])->toEndWith("/app/consults/{$consult->id}/review");
});

it('asks nobody when there is nothing to ask', function (Closure $because): void {
    [$consult] = RatingFixtures::consult($this->patient, 31);
    $because($this->patient, $consult);
    wp15cAsk();
    expect(wp15cAsked($this->patient))->toBe(0);
})->with([
    'a complaint about it is open' => [fn (User $patient, $consult) => ComplaintFixtures::filed($patient, visit: $consult->booking_id)],
    'it was reviewed already' => [fn (User $patient, $consult) => Review::factory()->create(['consult_id' => $consult->id, 'author_user_id' => $patient->id])],
    'it could not be completed' => [fn (User $patient, $consult) => DB::table('consults')->where('id', $consult->id)->update(['close_kind' => 'unable_to_complete', 'service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound'])],
    'the clock stood still for hours' => [fn (User $patient, $consult) => test()->clock->advance('3 hours')],
]);

it('asks again nobody whose complaint has its answer, but asks them once', function (): void {
    [$consult] = RatingFixtures::consult($this->patient, 31);
    ComplaintFixtures::answered(SupportFixtures::staff(), ComplaintFixtures::filed($this->patient, visit: $consult->booking_id));
    wp15cAsk();
    expect(wp15cAsked($this->patient))->toBe(1);
});

it('asks who may give one, never a caregiver and never whom the consult is hidden from', function (): void {
    $person = ComplaintFixtures::person($this->patient);
    $caregiver = BookingFixtures::caregiver($person, ['bookings']);
    $reader = MyBookingFixtures::reader($person);
    RatingFixtures::consult($this->patient, 31);
    wp15cAsk();
    expect([wp15cAsked($this->patient), wp15cAsked($caregiver), wp15cAsked($reader)])->toBe([1, 0, 0]);
});

it('tells the admins once about one that waits longer than seven days', function (): void {
    $admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
    $office = SupportFixtures::staff();
    $late = function (): int {
        app()->forgetScopedInstances();
        app()->call([new LateReviewsJob, 'handle']);

        return AccessFixtures::notices(test()->admin, LateReviewsJob::NOTICE);
    };
    $this->admin = $admin;
    Review::factory()->create(['created_at' => $this->clock->now()->subDays(6)]);
    expect($late())->toBe(0);
    $this->clock->advance('1 day');
    expect($late())->toBe(1)->and($late())->toBe(1)->and(AccessFixtures::notices($office, LateReviewsJob::NOTICE))->toBe(0);

    // Another one has become late: now they hear it again.
    Review::factory()->create(['created_at' => $this->clock->now()->subDays(7)]);
    expect($late())->toBe(2);
});
