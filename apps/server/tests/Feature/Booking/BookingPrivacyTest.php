<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The privacy reading of the page contract of WP-12a: a consult the person hid from somebody does not exist for them (H1, plan-WP-08
 * decision 18), nobody learns a hidden time from a refusal, a reader sees only what was confirmed (L3), the home stays with those
 * who may see it (M3), and nothing typed about health lands in the session (L8).
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
    $this->caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']);
    // The caregiver booked it, and the patient hid it from them afterwards.
    $this->booking = BookingFixtures::held($this->caregiver, $this->person->id, $this->slot);
    app()->forgetScopedInstances();
});

function wp12a_hide(Booking $booking, ?User $from): void
{
    PrivacyRule::factory()->create([
        'person_id' => $booking->person_id, 'item_type' => 'consult', 'item_id' => DB::table('consults')->where('booking_id', $booking->id)->value('id'),
        'hidden_from_user_id' => $from?->id,
    ]);
    app()->forgetScopedInstances();
}

/** An adult of the family the bookings are only shared with. */
function wp12a_reader(): User
{
    [$reader, $person] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult(PeopleFixtures::group(test()->person), $person, manages: false);
    PeopleFixtures::share(test()->person, $reader, ['bookings']);
    app()->forgetScopedInstances();

    return $reader;
}

/** A no as the client gets it: everything but the id of the request and the address that was asked. */
function wp12a_no_as_sent(TestResponse $answer, string $id): array
{
    $body = str_replace($id, '<id>', (string) $answer->getContent());

    return [$answer->status(), $answer->headers->get('ETag'), preg_replace('/"request_id":"[^"]*"/', '"request_id":""', $body)];
}

it('answers a hidden booking as one that does not exist, on every write that is built, also to who booked it', function (string $path, array $sent): void {
    wp12a_hide($this->booking, $this->caregiver);
    $unknown = (string) Str::uuid7();
    $web = function (string $id) use ($path, $sent): array {
        PeopleFixtures::web($this->caregiver);

        return wp12a_no_as_sent(PeopleFixtures::form('post', "/app/people/{$this->person->id}/bookings/{$id}/{$path}", $sent), $id);
    };
    $head = PeopleFixtures::app($this->caregiver);
    $app = function (string $id) use ($path, $sent, $head): array {
        return wp12a_no_as_sent(PeopleFixtures::api('post', "/api/v1/bookings/{$id}/{$path}", $sent, [...$head, 'Idempotency-Key' => (string) Str::uuid()]), $id);
    };

    foreach ([$web, $app] as $ask) {
        $hidden = $ask($this->booking->id);
        expect($hidden[0])->toBe(404)->and($hidden)->toBe($ask($unknown));
    }
    expect($this->booking->refresh()->status)->toBe('pending_payment');
})->with([
    'pay' => ['pay', ['use_wallet' => false, 'total' => 500]],
    'consent' => ['consent', ['consent' => true, 'version' => 1, 'shown_locale' => 'bn']],
]);

it('leaves a hidden consult out of the list and of every question about one booking', function (?string $from): void {
    $access = fn (): BookingAccess => app(BookingAccess::class);
    expect($access()->visible($this->caregiver, $this->person->id)->pluck('id')->all())->toBe([$this->booking->id])
        ->and($access()->find($this->caregiver, $this->person->id, $this->booking->id)->id)->toBe($this->booking->id);

    wp12a_hide($this->booking, $from === null ? null : $this->caregiver);
    $policy = app(BookingPolicy::class);
    expect($access()->visible($this->caregiver, $this->person->id)->count())->toBe(0)
        ->and(fn () => $access()->find($this->caregiver, $this->person->id, $this->booking->id))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $access()->openAsReader($this->caregiver, $this->booking->id))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $access()->openAsSide($this->caregiver, $this->booking->id))->toThrow(NotFoundHttpException::class)
        ->and($policy->view($this->caregiver, $this->booking)->status())->toBe(404)
        ->and($policy->change($this->caregiver, $this->booking)->status())->toBe(404)
        // The person sees everything of their own.
        ->and($access()->visible($this->user, $this->person->id)->count())->toBe(1)
        ->and($access()->openAsSide($this->user, $this->booking->id)->id)->toBe($this->booking->id);
})->with(['from this caregiver' => ['caregiver'], 'from everybody' => [null]]);

it('sends no notice about a hidden consult, also when it was not hidden for the last one', function (): void {
    $sent = fn (User $user): int => AccessFixtures::notices($user, BookingNotices::MOVED);
    app(BookingNotices::class)->patient($this->booking, BookingNotices::MOVED);
    expect([$sent($this->user), $sent($this->caregiver)])->toBe([1, 1]);

    // Another time, because the same change is told once. A text that waits is asked again when it leaves (BookingTextsTest).
    wp12a_hide($this->booking, $this->caregiver);
    app(BookingNotices::class)->patient($this->booking, BookingNotices::MOVED, $this->booking->scheduled_start?->addHour());
    expect([$sent($this->user), $sent($this->caregiver)])->toBe([2, 1]);
});

it('tells who is not the person one neutral sentence about a clash, hidden or not', function (): void {
    $other = BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:15');
    $words = function (User $booker) use ($other): string {
        app()->forgetScopedInstances();
        try {
            app(BookConsult::class)->handle($booker, $this->person->id, BookingFixtures::order($booker, $this->person->id, $other));
        } catch (BookingProblem $no) {
            expect([$no->problem, $no->facts])->toBe(['time_clash', []]);

            return $no->words();
        }
        $this->fail('the booking went through');
    };
    app()->setLocale('en');
    $seen = $words($this->caregiver);
    wp12a_hide($this->booking, $this->caregiver);

    expect($seen)->toBe('This time does not work for Rahima Begum. Please choose another.')
        ->and($words($this->caregiver))->toBe($seen)
        ->and($words($this->user))->toBe('You already have a consult at that time.')
        ->and(BookingProblem::timeClash(PersonBasis::Caregiver, null)->words())->toBe('This time does not work for this person. Please choose another.');
});

it('shows a reader only what was confirmed at least once', function (): void {
    $reader = wp12a_reader();
    $sees = function () use ($reader): array {
        app()->forgetScopedInstances();
        $access = app(BookingAccess::class);

        return [$access->visible($reader, $this->person->id)->count(), $access->sees($reader, $this->booking->refresh())];
    };
    expect($sees())->toBe([0, false]);

    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'cancelled']);
    expect($sees())->toBe([0, false]);
    DB::table('booking_status_history')->insert(['booking_id' => $this->booking->id, 'from_status' => 'pending_payment', 'to_status' => 'confirmed', 'changed_at' => now()]);
    expect($sees())->toBe([1, true]);
    expect(fn () => app(BookingAccess::class)->openAsSide($reader, $this->booking->id))->toThrow(NotFoundHttpException::class);
});

it('gives the home area to the side, and to a caregiver only with the right to act for the person', function (): void {
    $home = fn (User $viewer): ?string => app(BookingAccess::class)->homeArea($viewer, $this->person->id);
    $reader = wp12a_reader();

    expect($home($this->user))->toBe($this->person->upazila_id)
        ->and($home($this->caregiver))->toBeNull()
        ->and($home(BookingFixtures::caregiver($this->person, ['bookings', 'act_for'])))->toBe($this->person->upazila_id)
        ->and($home(BookingFixtures::caregiver($this->person, ['act_for'])))->toBeNull()
        ->and($home($reader))->toBeNull();
});

it('keeps the answers of the form and the ticked signs out of the session when a form is refused', function (): void {
    Route::middleware('web')->post('/_wp12a_refused', fn (Request $request) => $request->validate(['answers' => 'integer', 'signs' => 'integer', 'day' => 'integer']));
    $this->post('/_wp12a_refused', ['answers' => ['q' => 'chest pain'], 'signs' => ['s1'], 'day' => 'x'])->assertSessionHasErrors(['answers', 'signs', 'day']);

    expect(session()->getOldInput())->toBe(['day' => 'x']);
});

it('opens the form and the recording to a caregiver only on the text that says so, and booking, moving and paying on any', function (): void {
    $old = BookingFixtures::caregiver($this->person, ['bookings', 'payments'], 1);
    $payer = BookingFixtures::caregiver($this->person, ['payments']);
    $reader = wp12a_reader();
    $access = function (): BookingAccess {
        app()->forgetScopedInstances();

        return app(BookingAccess::class);
    };

    expect($access()->side($old, $this->person->id))->toBe(PersonBasis::Caregiver)
        ->and($access()->openAsSide($old, $this->booking->id)->id)->toBe($this->booking->id)
        ->and($access()->openAsPayer($old, $this->booking->id)->id)->toBe($this->booking->id)
        ->and($access()->opensForm($old, $this->person->id))->toBeFalse()
        // They see the booking anyway, so they hear why and what to do, not a bare 404.
        ->and(fn () => $access()->formSide($old, $this->person->id))->toThrow(BookingProblem::class, 'form_not_agreed')
        ->and(fn () => $access()->openAsFormSide($old, $this->booking->id))->toThrow(BookingProblem::class, 'form_not_agreed')
        ->and(fn () => $access()->openAsFormSide($old, (string) Str::uuid7()))->toThrow(NotFoundHttpException::class)
        ->and($access()->opensForm($reader, $this->person->id))->toBeFalse()
        ->and(fn () => $access()->formSide($reader, $this->person->id))->toThrow(NotFoundHttpException::class)
        // The text alone opens nothing: the scope is asked as before.
        ->and($access()->opensForm($payer, $this->person->id))->toBeFalse()
        ->and($access()->formSide($this->caregiver, $this->person->id))->toBe(PersonBasis::Caregiver)
        ->and($access()->openAsFormSide($this->caregiver, $this->booking->id)->id)->toBe($this->booking->id)
        ->and($access()->formSide($this->user, $this->person->id))->toBe(PersonBasis::Own);

    wp12a_hide($this->booking, $this->caregiver);
    expect(fn () => $access()->openAsFormSide($this->caregiver, $this->booking->id))->toThrow(NotFoundHttpException::class);
});

it('says to an old caregiver why the form is closed, and names only who can read it', function (): void {
    $old = BookingFixtures::caregiver($this->person, ['bookings'], 1);
    DB::table('persons')->where('user_id', $old->id)->update(['display_name' => 'Old Helper']);
    app()->setLocale('en');
    app()->forgetScopedInstances();
    $parts = app(BookingParts::class);

    expect($parts->formClosed($old, $this->person->id))->toContain('invite you again')
        ->and($parts->formClosed($this->caregiver, $this->person->id))->toBeNull()
        ->and($parts->formClosed($this->user, $this->person->id))->toBeNull()
        ->and($parts->readers($this->user, $this->booking)['names'])->toBe(['Karim Uddin']);
});
