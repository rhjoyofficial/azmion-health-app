<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * "A doctor now" in the app (spec/05 M04): the Actions of the website by the token, and answers of the shape openapi.yaml gives.
 */

const W12B_ENTRIES = '/instant-queue/entries';

const W12B_ENTRY = '/instant-queue/entries/{booking}';

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    Queue::fake();
    BookingFixtures::shop();
    $this->doctor = RosterFixtures::doctor();
    $this->shift = Q::shift($this->doctor);
    Q::price();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->tokens = [];
});

/** @param array<string, mixed> $data @param array<string, string> $headers */
function w12b_app(User $user, string $method, string $path, array $data = [], array $headers = []): TestResponse
{
    // The token first: making it asks who is signed in, and that answer would stay for the request.
    $tokens = test()->tokens;
    $tokens[$user->id] ??= PeopleFixtures::app($user);
    test()->tokens = $tokens;
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();

    return test()->json($method, "/api/v1{$path}", $data, [...$tokens[$user->id], 'Idempotency-Key' => (string) Str::uuid(), ...$headers]);
}

/** @param array<string, mixed> $values @return array<string, mixed> */
function w12b_wish(array $values = []): array
{
    return ['mode' => 'video', 'fee_shown_taka' => Q::FEE, 'danger_check_id' => BookingFixtures::clearCheck(test()->user, test()->person->id), ...$values];
}

it('holds a consult until it is paid', function (): void {
    $held = w12b_app($this->user, 'POST', W12B_ENTRIES, w12b_wish())->assertCreated();
    OpenApiAnswer::assertMatches(W12B_ENTRIES, 'post', $held);
    $booking = Booking::query()->sole();
    expect($held->json('data.id'))->toBe($booking->id)->and($held->json('data.status'))->toBe('pending_payment');

    $read = function () use ($booking): TestResponse {
        $answer = w12b_app($this->user, 'GET', W12B_ENTRIES."/{$booking->id}")->assertOk();
        OpenApiAnswer::assertMatches(W12B_ENTRY, 'get', $answer);

        return $answer;
    };
    expect($read()->json('data.state'))->toBe('unpaid');
});

it('shows the place, then the doctor with the BMDC number', function (): void {
    $booking = Q::paid(Q::unpaid($this->user, $this->person));
    $waiting = w12b_app($this->user, 'GET', W12B_ENTRIES."/{$booking->id}")->assertOk();
    OpenApiAnswer::assertMatches(W12B_ENTRY, 'get', $waiting);
    expect($waiting->json('data.state'))->toBe('waiting')->and($waiting->json('data.ahead'))->toBe(0)->and($waiting->json('data.leave_share_bp'))->toBe(10000)
        ->and($waiting->json('data.doctor'))->toBeNull();

    Q::tick();
    app(AcceptOffer::class)->handle(Q::login($this->doctor), Q::entry($booking)->id);
    $taken = w12b_app($this->user, 'GET', W12B_ENTRIES."/{$booking->id}")->assertOk();
    OpenApiAnswer::assertMatches(W12B_ENTRY, 'get', $taken);
    expect($taken->json('data.state'))->toBe('assigned')->and($taken->json('data.doctor.bmdc_number'))->toBe($this->doctor->refresh()->bmdc_number);
});

it('leaves with the share that was shown, and never with less than that', function (): void {
    $booking = Q::paid(Q::unpaid($this->user, $this->person));
    Q::tick();
    app(AcceptOffer::class)->handle(Q::login($this->doctor), Q::entry($booking)->id);
    // The page still showed the whole fee of a moment before the doctor said yes.
    $wrong = w12b_app($this->user, 'DELETE', W12B_ENTRIES."/{$booking->id}", ['share_bp' => 10000])->assertStatus(409);
    OpenApiAnswer::assertMatches(W12B_ENTRY, 'delete', $wrong);
    expect($wrong->json('code'))->toBe('share_changed')->and($booking->refresh()->status)->toBe('assigned');

    $left = w12b_app($this->user, 'DELETE', W12B_ENTRIES."/{$booking->id}", ['share_bp' => 5000])->assertOk();
    OpenApiAnswer::assertMatches(W12B_ENTRY, 'delete', $left);
    expect(Q::state($booking))->toBe(['cancelled', 'left', 'queue_left 5000', 'cancelled']);
});

it('makes one consult of one key, and names the running one for another', function (): void {
    $key = ['Idempotency-Key' => (string) Str::uuid()];
    $sent = w12b_wish();
    $first = w12b_app($this->user, 'POST', W12B_ENTRIES, $sent, $key)->assertCreated();
    $again = w12b_app($this->user, 'POST', W12B_ENTRIES, $sent, $key)->assertCreated();
    expect($again->json('data.id'))->toBe($first->json('data.id'))->and(Booking::query()->count())->toBe(1);

    $other = w12b_app($this->user, 'POST', W12B_ENTRIES, w12b_wish())->assertStatus(409);
    OpenApiAnswer::assertMatches(W12B_ENTRIES, 'post', $other);
    expect($other->json('code'))->toBe('already_in_line')->and($other->json('booking_id'))->toBe($first->json('data.id'));
});

it('is the same 404 for the place of somebody else, for a booked time and for one that does not exist', function (string $method): void {
    $booking = Q::paid(Q::unpaid($this->user, $this->person));
    [$stranger] = BookingFixtures::signedUp();
    $data = $method === 'DELETE' ? ['share_bp' => 10000] : [];
    foreach ([[$stranger, $booking->id], [$this->user, (string) Str::uuid7()], [$this->user, w12b_bookedTime()]] as [$who, $id]) {
        w12b_app($who, $method, W12B_ENTRIES."/{$id}", $data)->assertNotFound();
    }
    expect(Q::state($booking)[0])->toBe('in_queue');
})->with(['GET', 'DELETE']);

function w12b_bookedTime(): string
{
    return BookingFixtures::held(test()->user, test()->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'))->id;
}

it('lets nobody sell to a person they do not act for', function (): void {
    [$stranger] = BookingFixtures::signedUp();
    w12b_app($stranger, 'POST', W12B_ENTRIES, w12b_wish(['person_id' => $this->person->id]))->assertNotFound();
    expect(Booking::query()->count())->toBe(0);
});
