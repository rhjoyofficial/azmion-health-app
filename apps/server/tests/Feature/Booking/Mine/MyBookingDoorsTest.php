<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The doors of group B of WP-12a: moving and cancelling on the website and in the app, the bookings of the app, and that a consult the
 * person hid from somebody answers every door as an id that does not exist. What a move and a cancel DO is held by
 * Change/MoveBookingTest and Change/CancelBookingTest.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    $this->free = BookingFixtures::slot($this->doctor, '2027-01-19 10:00');
    $this->base = "/app/people/{$this->person->id}/bookings";
    $this->apps = [];
});

/** The headers of the app of this login. One sign-in for the test: a new one writes its own notice and audit rows. @return array<string, string> */
function wp12a_b_signed_in(User $user): array
{
    $apps = test()->apps;
    $apps[$user->id] ??= PeopleFixtures::app($user);
    test()->apps = $apps;

    return $apps[$user->id];
}

/** The app as this login, with a new idempotency key. @param array<string, string|null> $headers null takes a header away */
function wp12a_b_app(User $user, string $method, string $path, array $data = [], array $headers = []): TestResponse
{
    return PeopleFixtures::api($method, "/api/v1{$path}", $data, array_filter([...wp12a_b_signed_in($user), 'Idempotency-Key' => (string) Str::uuid(), ...$headers]));
}

/** A form of the page of the booking, as this login. */
function wp12a_b_form(User $user, string $what, array $sent, ?string $bookingId = null): TestResponse
{
    PeopleFixtures::web($user);
    $here = test()->base.'/'.($bookingId ?? test()->booking->id);

    return PeopleFixtures::form('post', "{$here}/{$what}", $sent, $here);
}

/** A no as the client gets it: everything but the id of the request and the address that was asked. @return list<mixed> */
function wp12a_b_no(TestResponse $answer, string $id): array
{
    $body = str_replace($id, '<id>', (string) $answer->getContent());

    return [$answer->status(), $answer->headers->get('ETag'), $answer->headers->get('Location'), preg_replace('/"request_id":"[^"]*"/', '"request_id":""', $body)];
}

describe('on the website', function (): void {
    it('moves the booking and goes back to its page', function (): void {
        $answer = wp12a_b_form($this->user, 'move', ['slot_id' => $this->free, 'version' => MyBookingFixtures::version($this->booking->id)]);

        $answer->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect("{$this->base}/{$this->booking->id}");
        expect($this->booking->refresh()->slot_id)->toBe($this->free);
    });

    it('cancels it with the share that was shown, and goes back to its page', function (): void {
        $answer = wp12a_b_form($this->user, 'cancel', ['share_bp' => 10_000, 'refund_to' => 'original_method', 'version' => MyBookingFixtures::version($this->booking->id)]);

        $answer->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect("{$this->base}/{$this->booking->id}");
        expect($this->booking->refresh()->status)->toBe('cancelled')
            ->and(MyBookingFixtures::debt($this->booking->id))->toBe([10_000, 'patient_cancel', 'original_method']);
    });

    it('cancels an unpaid booking, where no share is shown', function (): void {
        $unpaid = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        app()->forgetScopedInstances();
        wp12a_b_form($this->user, 'cancel', ['share_bp' => null, 'refund_to' => null, 'version' => MyBookingFixtures::version($unpaid->id)], $unpaid->id)
            ->assertSessionHasNoErrors()->assertStatus(303);

        expect($unpaid->refresh()->status)->toBe('cancelled')->and(MyBookingFixtures::debt($unpaid->id))->toBe([null, null, null]);
    });

    it('ends an unpaid booking without a version, as the page of the steps sends it, and never one that was paid meanwhile', function (): void {
        $unpaid = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-19 09:00'));
        wp12a_b_form($this->user, 'cancel', ['share_bp' => null, 'version' => null], $unpaid->id)->assertStatus(303);
        expect($unpaid->refresh()->status)->toBe('cancelled');

        // Paid in the other tab: the page that opens is the paid consult, and it has to say why the time was not let go (WALK-W12A-4, 1).
        // Its own field: a refusal under `form` belongs to the part of the page that sent it.
        $before = MyBookingFixtures::picture();
        $late = wp12a_b_form($this->user, 'cancel', ['share_bp' => null, 'version' => null]);
        expect(PeopleFixtures::errors($late))->toBe(['let_go' => Words::get('booking_errors.paid_meanwhile')])
            ->and(MyBookingFixtures::picture())->toEqual($before);

        // The same from a page that did send its version, one of before the payment (WALK-W12A-5, 3).
        $old = MyBookingFixtures::version($this->booking->id);
        DB::table('bookings')->where('id', $this->booking->id)->update(['updated_at' => '2027-01-15 06:00:09+00']);
        $before = MyBookingFixtures::picture();
        $crossed = wp12a_b_form($this->user, 'cancel', ['share_bp' => null, 'version' => $old]);
        expect(PeopleFixtures::errors($crossed))->toBe(['let_go' => Words::get('booking_errors.paid_meanwhile')])
            ->and(MyBookingFixtures::picture())->toEqual($before);

        // With a share there is a page that knew the version: without it nothing is cancelled.
        wp12a_b_form($this->user, 'cancel', ['share_bp' => 10_000, 'refund_to' => 'wallet', 'version' => null]);
        expect(MyBookingFixtures::picture())->toEqual($before);
    });

    it('refuses what it cannot read, beside the field, and writes nothing', function (string $what, array $sent, string $field): void {
        $before = MyBookingFixtures::picture();
        $answer = wp12a_b_form($this->user, $what, ['version' => MyBookingFixtures::version($this->booking->id), ...$sent]);

        expect(PeopleFixtures::errors($answer))->toHaveKey($field)->and(MyBookingFixtures::picture())->toEqual($before);
    })->with([
        'no time' => ['move', [], 'slot_id'],
        'a time that is no id' => ['move', ['slot_id' => 'monday'], 'slot_id'],
        'a list of times' => ['move', ['slot_id' => ['a']], 'slot_id'],
        'no share' => ['cancel', [], 'share_bp'],
        'a share over all' => ['cancel', ['share_bp' => 10_001], 'share_bp'],
        'a share with a point' => ['cancel', ['share_bp' => 0.5], 'share_bp'],
        'a third way back' => ['cancel', ['share_bp' => 10_000, 'refund_to' => 'cash'], 'refund_to'],
    ]);

    it('says the reason in words on the page when the rule says no', function (): void {
        $version = MyBookingFixtures::version($this->booking->id);
        CalendarFixtures::hold($this->free);
        $taken = wp12a_b_form($this->user, 'move', ['slot_id' => $this->free, 'version' => $version]);
        expect(array_values(PeopleFixtures::errors($taken)))->toBe([Words::get('booking_errors.slot_taken')]);

        $this->clock->set('2027-01-16 12:00:00');
        $less = wp12a_b_form($this->user, 'cancel', ['share_bp' => 10_000, 'refund_to' => 'wallet', 'version' => $version]);
        expect(array_values(PeopleFixtures::errors($less)))->toBe([Words::get('booking_errors.share_changed')])
            ->and($this->booking->refresh()->status)->toBe('confirmed');
    });

    it('is a 404 for a reader and for a caregiver without the bookings, whatever is sent', function (): void {
        $sent = ['slot_id' => $this->free, 'share_bp' => 10_000, 'version' => MyBookingFixtures::version($this->booking->id)];
        foreach ([MyBookingFixtures::reader($this->person), BookingFixtures::caregiver($this->person, ['vault_all'])] as $nobody) {
            foreach (['move', 'cancel'] as $what) {
                wp12a_b_form($nobody, $what, $sent)->assertNotFound();
            }
        }
        expect($this->booking->refresh()->status)->toBe('confirmed');
    });
});

describe('in the app', function (): void {
    it('lists the bookings of the own person and of a person it cares for', function (): void {
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        $childs = MyBookingFixtures::paid($this->user, $child->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        MyBookingFixtures::basket($this->booking);
        $own = wp12a_b_app($this->user, 'GET', '/bookings')->assertOk()->assertHeaderMissing('ETag');
        OpenApiAnswer::assertMatches('/bookings', 'get', $own);
        $row = $own->json('data.0');

        expect($own->json('data'))->toHaveCount(1)
            ->and(BookingPagesContract::typeMismatches('ApiBooking', $row))->toBe([])
            ->and([$row['id'], $row['person_id'], $row['cancel_share_bp'], $row['cancel_taka'], $row['refund_taka'], $row['refund_state'], $row['doctor_cannot_come']])->toBe([$this->booking->id, $this->person->id, 10_000, 500, null, null, false])
            ->and($row['scheduled_end'])->toBe('2027-01-17T03:30:00Z')
            ->and(wp12a_b_app($this->user, 'GET', "/bookings?filter[person_id]={$child->id}")->json('data.0.id'))->toBe($childs->id)
            ->and(wp12a_b_app($this->user, 'GET', '/bookings?filter[tab]=past')->assertOk()->json('data'))->toBe([]);
    });

    it('refuses a filter it does not know, and a person who is not theirs is a 404', function (): void {
        [, $stranger] = BookingFixtures::signedUp();
        foreach (['filter[tab]=all', 'filter[tab][]=past', 'filter[doctor]=x', 'filter=x', 'cursor=x', 'filter[person_id][]=x'] as $query) {
            wp12a_b_app($this->user, 'GET', "/bookings?{$query}")->assertUnprocessable();
        }
        foreach ([$stranger->id, Str::uuid7(), 'me'] as $id) {
            wp12a_b_app($this->user, 'GET', "/bookings?filter[person_id]={$id}")->assertNotFound();
        }
    });

    it('asks the same number of questions for one row and for six', function (): void {
        $ask = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            wp12a_b_app($this->user, 'GET', '/bookings')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $ask();
        $one = $ask();
        foreach (range(10, 14) as $hour) {
            MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), "2027-01-17 {$hour}:00"));
        }

        expect($ask())->toBe($one);
    });

    it('gives one booking with its version to the side, and without both the version and the side to a reader', function (): void {
        $side = wp12a_b_app($this->user, 'GET', "/bookings/{$this->booking->id}")->assertOk();
        OpenApiAnswer::assertMatches('/bookings/{booking}', 'get', $side);
        expect($side->headers->get('ETag'))->toBe(MyBookingFixtures::version($this->booking->id));

        $reader = MyBookingFixtures::reader($this->person);
        $read = wp12a_b_app($reader, 'GET', "/bookings/{$this->booking->id}")->assertOk()->assertHeaderMissing('ETag');
        OpenApiAnswer::assertMatches('/bookings/{booking}', 'get', $read);
        expect(array_intersect(['pay_by', 'cancel_share_bp', 'cancel_taka', 'refund_taka', 'refund_state'], array_keys($read->json('data'))))->toBe([])
            ->and(array_diff_key($side->json('data'), $read->json('data')))->toHaveKeys(['pay_by', 'cancel_share_bp', 'cancel_taka', 'refund_taka', 'refund_state'])
            ->and(DB::table('access_logs')->where('user_id', $reader->id)->where('subject_id', $this->booking->id)->value('basis'))->toBe('share')
            ->and(DB::table('access_logs')->where('user_id', $this->user->id)->count())->toBe(0);
    });

    it('moves and cancels with the version of the booking, and answers with the new one', function (): void {
        $here = "/bookings/{$this->booking->id}";
        $version = MyBookingFixtures::version($this->booking->id);
        $moved = wp12a_b_app($this->user, 'POST', "{$here}/reschedule", ['slot_id' => $this->free], ['If-Match' => $version])->assertOk();
        OpenApiAnswer::assertMatches('/bookings/{booking}/reschedule', 'post', $moved);
        expect($moved->headers->get('ETag'))->toBe(MyBookingFixtures::version($this->booking->id))->not->toBe($version)
            ->and($moved->json('data.scheduled_start'))->toBe('2027-01-19T04:00:00Z');

        $cancelled = wp12a_b_app($this->user, 'POST', "{$here}/cancel", ['share_bp' => 10_000, 'refund_to' => 'wallet'], ['If-Match' => (string) $moved->headers->get('ETag')])->assertOk();
        OpenApiAnswer::assertMatches('/bookings/{booking}/cancel', 'post', $cancelled);
        expect($cancelled->json('data.status'))->toBe('cancelled')->and(MyBookingFixtures::debt($this->booking->id))->toBe([10_000, 'patient_cancel', 'wallet']);
    });

    it('asks for the version, and refuses an old one', function (string $what, array $sent): void {
        $path = "/bookings/{$this->booking->id}/{$what}";
        $old = MyBookingFixtures::version($this->booking->id);
        DB::table('bookings')->where('id', $this->booking->id)->update(['updated_at' => '2027-01-15 06:00:09+00']);
        // A free time: one that is gone is told first, because the times are locked before the booking.
        $sent = $what === 'reschedule' ? ['slot_id' => $this->free] : $sent;
        wp12a_b_signed_in($this->user);
        $before = MyBookingFixtures::picture();
        $without = wp12a_b_app($this->user, 'POST', $path, $sent)->assertStatus(428);
        $stale = wp12a_b_app($this->user, 'POST', $path, $sent, ['If-Match' => $old])->assertStatus(412);

        OpenApiAnswer::assertMatches("/bookings/{booking}/{$what}", 'post', $without);
        OpenApiAnswer::assertMatches("/bookings/{booking}/{$what}", 'post', $stale);
        expect(MyBookingFixtures::picture())->toEqual($before);
    })->with([
        'reschedule' => ['reschedule', []],
        'cancel' => ['cancel', ['share_bp' => 10_000, 'refund_to' => 'wallet']],
    ]);

    it('says that it is paid when no share is sent with an old version, and still asks for a version', function (): void {
        $path = "/bookings/{$this->booking->id}/cancel";
        $old = MyBookingFixtures::version($this->booking->id);
        DB::table('bookings')->where('id', $this->booking->id)->update(['updated_at' => '2027-01-15 06:00:09+00']);
        wp12a_b_signed_in($this->user);
        $before = MyBookingFixtures::picture();
        $paid = wp12a_b_app($this->user, 'POST', $path, ['share_bp' => null], ['If-Match' => $old])->assertStatus(409);
        $without = wp12a_b_app($this->user, 'POST', $path, ['share_bp' => null])->assertStatus(428);

        OpenApiAnswer::assertMatches('/bookings/{booking}/cancel', 'post', $paid);
        OpenApiAnswer::assertMatches('/bookings/{booking}/cancel', 'post', $without);
        expect([$paid->json('code'), $paid->json('title')])->toBe(['share_changed', Words::get('booking_errors.paid_meanwhile')])
            ->and(MyBookingFixtures::picture())->toEqual($before);
    });

    it('gives the other free times of the day when the new time is taken', function (): void {
        CalendarFixtures::hold($this->free);
        $other = BookingFixtures::slot($this->doctor, '2027-01-19 11:00');
        BookingFixtures::slot($this->doctor, '2027-01-20 11:00');
        $answer = wp12a_b_app($this->user, 'POST', "/bookings/{$this->booking->id}/reschedule", ['slot_id' => $this->free], ['If-Match' => MyBookingFixtures::version($this->booking->id)])->assertStatus(409);

        OpenApiAnswer::assertMatches('/bookings/{booking}/reschedule', 'post', $answer);
        expect($answer->json('code'))->toBe('slot_taken')->and(array_column($answer->json('free_slots'), 'id'))->toBe([$other]);
    });

    it('cancels once however often the same key is sent', function (): void {
        $head = ['If-Match' => MyBookingFixtures::version($this->booking->id), 'Idempotency-Key' => (string) Str::uuid()];
        $sent = ['share_bp' => 10_000, 'refund_to' => 'wallet'];
        $first = wp12a_b_app($this->user, 'POST', "/bookings/{$this->booking->id}/cancel", $sent, $head)->assertOk();
        $again = wp12a_b_app($this->user, 'POST', "/bookings/{$this->booking->id}/cancel", $sent, $head)->assertOk();

        expect($again->json())->toEqual($first->json())
            ->and(DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('to_status', 'cancelled')->count())->toBe(1);
    });
});

it('answers a hidden booking as one that does not exist at every door of the group, also to the caregiver who booked it', function (string $method, string $web, ?string $app, array $sent, array $expected = [404]): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    $booking = MyBookingFixtures::paid($caregiver, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
    MyBookingFixtures::hide($booking, $caregiver);
    $unknown = (string) Str::uuid7();
    wp12a_b_signed_in($caregiver);
    $before = MyBookingFixtures::picture();
    $doors = [function (string $id) use ($caregiver, $method, $web, $sent): TestResponse {
        PeopleFixtures::web($caregiver);

        return PeopleFixtures::form($method, "{$this->base}/{$id}{$web}", $sent + ['version' => 'W/"'.str_repeat('0', 32).'"']);
    }, fn (string $id): TestResponse => wp12a_b_app($caregiver, strtoupper($method), "/bookings/{$id}{$app}", $sent, ['If-Match' => 'W/"'.str_repeat('0', 32).'"'])];

    foreach ($doors as $ask) {
        $hidden = wp12a_b_no($ask($booking->id), $booking->id);
        expect($expected)->toContain($hidden[0])->and($hidden)->toBe(wp12a_b_no($ask($unknown), $unknown));
    }
    expect(MyBookingFixtures::picture())->toEqual($before)
        ->and(DB::table('access_logs')->where('user_id', $caregiver->id)->count())->toBe(0);
})->with([
    'the page' => ['get', '', '', []],
    'move' => ['post', '/move', '/reschedule', ['slot_id' => '0194b3a0-0000-7000-8000-0000000000aa']],
    'move, with nothing sent' => ['post', '/move', '/reschedule', [], [302, 422]],
    'cancel' => ['post', '/cancel', '/cancel', ['share_bp' => 10_000, 'refund_to' => 'wallet']],
    'cancel, with nothing sent' => ['post', '/cancel', '/cancel', [], [302, 422]],
]);

it('lets the doctor of the booking read it in the app, and nobody else with a sign-in of a doctor', function (): void {
    $login = fn (string $doctorId): User => User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'));
    $read = function (string $doctorId) use ($login): TestResponse {
        return PeopleFixtures::api('GET', "/api/v1/bookings/{$this->booking->id}", [], MyBookingFixtures::doctorApp($login($doctorId)));
    };
    $answer = $read($this->doctor)->assertOk()->assertHeaderMissing('ETag');
    OpenApiAnswer::assertMatches('/bookings/{booking}', 'get', $answer);

    expect(BookingPagesContract::typeMismatches('ApiDoctorBooking', $answer->json('data')))->toBe([])
        ->and(array_keys($answer->json('data')))->toBe(['id', 'scheduled_start', 'scheduled_end', 'mode', 'label', 'status'])
        ->and(DB::table('access_logs')->where('user_id', $login($this->doctor)->id)->where('subject_id', $this->booking->id)->value('basis'))->toBe('consult');
    $read(CalendarFixtures::doctor())->assertNotFound();

    MyBookingFixtures::cancel($this->user, $this->booking->id, 10_000, 'wallet');
    $read($this->doctor)->assertNotFound();
});
