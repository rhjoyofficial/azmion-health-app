<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\BookingPurpose;
use App\Modules\Booking\Support\PaidBy;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * One human cannot sit on both sides of a call (plan-WP-12 decision 50): at a booked time the doctor is never the patient
 * and never somebody who acts for the patient. A doctor is a patient with a second login of the same number, so both logins are asked.
 * Other adults of the family may book: they choose this doctor knowingly.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    (new NotificationTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
});

/** This doctor is a patient too, with that login. */
function w12b_isAlso(string $doctorId, User $patient): void
{
    DB::statement('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p WHERE p.id = ? AND users.id = (SELECT user_id FROM doctors WHERE id = ?)', [$patient->id, $doctorId]);
    expect(DB::table('users')->where('phone_hash', DB::raw("(SELECT phone_hash FROM users WHERE id = '{$patient->id}')"))->count())->toBe(2);
    app()->forgetScopedInstances();
}

/** What booking this time answers, and that a no leaves nothing behind. @return array{0: string, 1: string|null} [word or status, sentence] */
function w12b_ownBook(User $user, string $personId, ?string $slotId = null): array
{
    app()->forgetScopedInstances();
    $slotId ??= test()->slot;
    try {
        return [app(BookConsult::class)->handle($user, $personId, BookingFixtures::order($user, $personId, $slotId))->status, null];
    } catch (BookingProblem $no) {
        expect(Booking::query()->count())->toBe(0)->and(CalendarFixtures::state($slotId)[0])->toBe('open')->and($no->status)->toBe(409);

        return [$no->problem, $no->words()];
    }
}

describe('booking', function (): void {
    it('refuses the doctor who books a time with themselves', function (): void {
        w12b_isAlso($this->doctor, $this->user);

        expect(w12b_ownBook($this->user, $this->person->id))->toBe(['own_doctor', __('booking_errors.own_doctor')]);
    });

    it('refuses the doctor who books for their child', function (): void {
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        w12b_isAlso($this->doctor, $this->user);

        expect(w12b_ownBook($this->user, $child->id))->toBe(['own_doctor', __('booking_errors.own_doctor_acts_for')]);
    });

    it('refuses the doctor who cares for the patient, whoever books and whatever the link opens, and names no link to others', function (array $scopes): void {
        $carer = BookingFixtures::caregiver($this->person, $scopes);
        w12b_isAlso($this->doctor, $carer);

        expect(w12b_ownBook($this->user, $this->person->id))->toBe(['own_doctor', __('booking_errors.own_doctor_other')]);
    })->with(['the bookings' => [['bookings']], 'only the vault' => [['prescriptions']]]);

    it('refuses the doctor whose link to the patient opens nothing: closeness counts, not access', function (): void {
        $carer = BookingFixtures::caregiver($this->person, []);
        w12b_isAlso($this->doctor, $carer);

        expect(app(PersonAccess::class)->anyBasis($carer, $this->person->id))->toBeNull()
            ->and(w12b_ownBook($this->user, $this->person->id))->toBe(['own_doctor', __('booking_errors.own_doctor_other')]);
    });

    it('lets the patient book when such a link is only an invitation, has ended or was taken back', function (Closure $link): void {
        $carer = BookingFixtures::caregiver($this->person, []);
        CaregiverLink::query()->where('caregiver_user_id', $carer->id)->update($link());
        w12b_isAlso($this->doctor, $carer);

        expect(w12b_ownBook($this->user, $this->person->id))->toBe(['pending_payment', null]);
    })->with([
        'an invitation' => [fn (): array => ['status' => 'invited', 'accepted_at' => null]],
        'its last day is over' => [fn (): array => ['created_at' => now()->subDays(2), 'accepted_at' => now()->subDays(2), 'valid_until' => now()->subDay()]],
        'taken back' => [fn (): array => ['status' => 'revoked', 'revoked_at' => now()]],
    ]);

    it('refuses a caregiver of the doctor in the same neutral words', function (): void {
        $carer = BookingFixtures::caregiver($this->person, ['bookings']);
        w12b_isAlso($this->doctor, $this->user);

        expect(w12b_ownBook($carer, $this->person->id))->toBe(['own_doctor', __('booking_errors.own_doctor_other')]);
    });

    it('lets another adult of the family book, also one who shares papers with the doctor', function (): void {
        [$doctorAsPatient, $doctorPerson] = BookingFixtures::signedUp();
        PeopleFixtures::adult(PeopleFixtures::group($doctorPerson), $this->person);
        PeopleFixtures::share($this->person, $doctorAsPatient, ['prescriptions']);
        w12b_isAlso($this->doctor, $doctorAsPatient);

        expect(w12b_ownBook($this->user, $this->person->id))->toBe(['pending_payment', null]);
    });

    it('lets everybody else book: another doctor for the child, an ended link, a doctor without a number', function (): void {
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        w12b_isAlso($this->doctor, $this->user);
        $other = CalendarFixtures::doctor();
        expect(w12b_ownBook($this->user, $child->id, BookingFixtures::slot($other, '2027-01-17 09:00'))[0])->toBe('pending_payment');

        [$third, $thirdPerson] = BookingFixtures::signedUp();
        $carer = BookingFixtures::caregiver($thirdPerson, ['bookings']);
        CaregiverLink::query()->where('caregiver_user_id', $carer->id)->update(['created_at' => now()->subDays(2), 'accepted_at' => now()->subDays(2), 'valid_until' => now()->subDay()]);
        w12b_isAlso($this->doctor, $carer);
        expect(w12b_ownBook($third, $thirdPerson->id)[0])->toBe('pending_payment');

        DB::table('users')->whereIn('id', [$third->id, DB::table('doctors')->where('id', $other)->value('user_id')])->update(['phone_hash' => null, 'phone_enc' => null, 'email' => DB::raw("id || '@example.test'")]);
        expect(w12b_ownBook($third, $thirdPerson->id, BookingFixtures::slot($other, '2027-01-18 09:00'))[0])->toBe('pending_payment');
    });

    it('answers the app with 409 and a word of its own', function (): void {
        w12b_isAlso($this->doctor, $this->user);
        $headers = PeopleFixtures::app($this->user);
        app()->forgetScopedInstances();
        app('auth')->forgetGuards();
        $answer = $this->json('POST', '/api/v1/bookings', ['slot_id' => $this->slot, 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE,
            'danger_check_id' => BookingFixtures::clearCheck($this->user, $this->person->id)], [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertStatus(409);

        OpenApiAnswer::assertMatches('/bookings', 'post', $answer);
        expect($answer->json('code'))->toBe('own_doctor')->and(Booking::query()->count())->toBe(0);
    });
});

describe('the page of the times', function (): void {
    it('says it before anything is chosen, offers no time and leads to the other doctors', function (): void {
        BookingFixtures::clearCheck($this->user, $this->person->id);
        PeopleFixtures::web($this->user);
        $page = "/app/people/{$this->person->id}/book/doctors/{$this->doctor}";
        [$component, $before] = PeopleFixtures::page($page);
        w12b_isAlso($this->doctor, $this->user);
        [, $props] = PeopleFixtures::page($page);

        expect($before['ownDoctor'])->toBeNull()->and($before['bookUrl'])->not->toBeNull()->and($before['times'])->toHaveCount(1)
            ->and($props['ownDoctor'])->toBe(__('booking_errors.own_doctor'))->and($props['bookUrl'])->toBeNull()->and($props['times'])->toBe([])
            ->and(array_sum(array_column($props['days'], 'free')))->toBe(0)
            ->and(BookingPagesContract::mismatchesFor($component, $props))->toBe([]);
    });
});

describe('after the time is held', function (): void {
    beforeEach(function (): void {
        $this->held = BookingFixtures::held($this->user, $this->person->id, $this->slot);
        app()->forgetScopedInstances();
    });

    it('takes no money once the doctor acts for the patient', function (): void {
        w12b_isAlso($this->doctor, BookingFixtures::caregiver($this->person, ['bookings']));

        expect(fn () => app(BookingPurpose::class)->assertPayable($this->user, $this->held->id))->toThrow(BookingProblem::class, 'own_doctor');
    });

    it('owes everything back when the money arrives all the same, and the time is free again', function (): void {
        w12b_isAlso($this->doctor, BookingFixtures::caregiver($this->person, ['bookings']));

        expect(app(ConfirmBooking::class)->handle($this->held->id, PaidBy::free())->value)->toBe('too_late')
            ->and(BookingFixtures::state($this->held->id)[0])->toBe('expired')
            ->and(MyBookingFixtures::debt($this->held->id)[0])->toBe(10000)
            ->and(CalendarFixtures::state($this->slot)[0])->toBe('open');
    });

    it('does not move a booking to another time of that doctor, and leaves it as it is', function (): void {
        app(ConfirmBooking::class)->handle($this->held->id, PaidBy::free(), $this->user);
        $to = BookingFixtures::slot($this->doctor, '2027-01-19 10:00');
        w12b_isAlso($this->doctor, BookingFixtures::caregiver($this->person, ['bookings']));
        $before = MyBookingFixtures::picture();

        expect(fn () => app(MoveBooking::class)->handle($this->user, $this->person->id, $this->held->id, $to, MyBookingFixtures::version($this->held->id)))
            ->toThrow(BookingProblem::class, 'own_doctor')
            ->and(MyBookingFixtures::picture())->toEqual($before);
    });
});
