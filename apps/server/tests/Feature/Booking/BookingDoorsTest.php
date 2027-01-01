<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteOf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The doors of WP-12a (plan-WP-12, route table): which key and which limiter stands before each route, and the three writes that
 * step 1 builds, on the website and in the app. The routes of the groups answer 404 until their group has built them.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
    $this->base = "/app/people/{$this->person->id}/bookings";
    $this->apps = [];
});

/** @return array<string, mixed> what the page of the times sends */
function wp12a_sent(string $slotId, array $values = []): array
{
    return ['slot_id' => $slotId, 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE,
        'danger_check_id' => BookingFixtures::clearCheck(test()->user, test()->person->id), ...$values];
}

/** The app as this patient (one sign-in for the test), with a new idempotency key. */
function wp12a_app(User $user, string $method, string $path, array $data = [], array $headers = []): TestResponse
{
    $apps = test()->apps;
    $apps[$user->id] ??= PeopleFixtures::app($user);
    test()->apps = $apps;
    // After the token: making one signs its user in, and the next user of a test would be taken for them.
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();

    return test()->json($method, "/api/v1{$path}", $data, [...$apps[$user->id], 'Idempotency-Key' => (string) Str::uuid(), ...$headers]);
}

it('has a key and a limiter before every route of the module, and the person where the address names one', function (): void {
    $table = [];
    foreach (Route::getRoutes() as $route) {
        /** @var RouteOf $route */
        if (! str_starts_with($route->getActionName(), 'App\Modules\Booking\\')) {
            continue;
        }
        $all = $route->gatherMiddleware();
        $table[(string) $route->getName()] = implode(' ', array_values(array_filter($all, fn (mixed $one): bool => is_string($one) && preg_match('/^(can|throttle|person|if-match|signed)(:|$)/', $one) === 1)));
    }
    ksort($table);

    expect($table)->toBe([
        'admin.booking-forms.show' => 'can:booking.intake.read throttle:api',
        'admin.booking-forms.voice-note' => 'can:booking.intake.read throttle:api signed',
        'admin.bookings.called' => 'can:booking.bookings.read_office throttle:api can:booking.bookings.change',
        'admin.bookings.cancel' => 'can:booking.bookings.read_office throttle:api can:booking.bookings.change',
        'admin.bookings.doctor-out' => 'can:booking.bookings.read_office throttle:api can:booking.doctor_emergency.act',
        'admin.bookings.doctor-out.store' => 'can:booking.bookings.read_office throttle:api can:booking.doctor_emergency.act throttle:booking_write',
        'admin.bookings.index' => 'can:booking.bookings.read_office throttle:api',
        'admin.bookings.no-show' => 'can:booking.bookings.read_office throttle:api can:booking.no_shows.override',
        'admin.bookings.show' => 'can:booking.bookings.read_office throttle:api',
        'api.bookings.cancel' => 'can:booking.bookings.change throttle:api if-match',
        'api.bookings.consent' => 'can:calls.consult_consent.give throttle:api',
        'api.bookings.index' => 'can:booking.bookings.change throttle:api',
        'api.bookings.intake.show' => 'can:booking.intake.read throttle:api',
        'api.bookings.intake.update' => 'can:booking.intake.fill throttle:api if-match',
        'api.bookings.pass-offer.decide' => 'can:booking.bookings.change throttle:booking_write',
        'api.bookings.pass-offer.show' => 'can:booking.bookings.change throttle:api',
        'api.bookings.reschedule' => 'can:booking.bookings.change throttle:booking_write if-match',
        'api.bookings.show' => 'can:booking.intake.read throttle:api',
        'api.bookings.store' => 'can:booking.consults.book throttle:booking_write',
        'api.bookings.voice-notes.show' => 'can:booking.intake.read throttle:api',
        'api.bookings.voice-notes.sound' => 'can:booking.intake.read throttle:api',
        'api.bookings.voice-notes.store' => 'can:booking.intake.fill throttle:upload',
        'api.danger-checks.store' => 'throttle:danger_check',
        'api.doctors.slots' => 'throttle:public',
        'api.duty.offers.accept' => 'can:doctor_portal.offers.respond throttle:api',
        'api.duty.offers.current' => 'can:doctor_portal.offers.respond throttle:api',
        'api.duty.offers.decline' => 'can:doctor_portal.offers.respond throttle:api',
        'api.duty.queue' => 'can:doctor_portal.queue.read_own throttle:api',
        'api.emergency-help' => 'throttle:public',
        'api.emergency-help.areas' => 'throttle:public',
        'api.instant-queue.destroy' => 'can:booking.queue.join throttle:api',
        'api.instant-queue.show' => 'can:booking.queue.join throttle:api',
        'api.instant-queue.store' => 'can:booking.queue.join throttle:booking_write',
        'api.referrals.consent' => 'can:booking.referrals.consent throttle:api',
        'api.referrals.store' => 'can:booking.referrals.create throttle:api',
        'app.book' => 'can:booking.consults.book throttle:api',
        'app.book.doctor' => 'can:booking.doctors.search throttle:api',
        'app.bookings' => 'can:booking.bookings.change throttle:api',
        'app.bookings.voice-notes.show' => 'signed can:booking.intake.read throttle:api',
        'app.instant.start' => 'can:booking.queue.join throttle:api',
        'app.people.assist.end' => 'can:booking.bookings.change throttle:api person:manage',
        'app.people.assist.show' => 'can:booking.bookings.change throttle:api person:manage',
        'app.people.book' => 'can:booking.consults.book throttle:api person:bookings',
        'app.people.book.doctors' => 'can:booking.doctors.search throttle:api person:bookings',
        'app.people.book.times' => 'can:booking.doctors.search throttle:api person:bookings',
        'app.people.bookings.cancel' => 'can:booking.bookings.change throttle:api person:bookings',
        'app.people.bookings.consent' => 'can:calls.consult_consent.give throttle:api person:bookings',
        'app.people.bookings.index' => 'can:booking.bookings.change throttle:api person:bookings',
        'app.people.bookings.intake' => 'can:booking.intake.fill throttle:api person:bookings',
        'app.people.bookings.move' => 'can:booking.bookings.change throttle:booking_write person:bookings',
        'app.people.bookings.new-doctor' => 'can:booking.bookings.change throttle:api person:bookings',
        'app.people.bookings.new-doctor.accept' => 'can:payments.fee_difference.decide throttle:booking_write person:bookings person:payments',
        'app.people.bookings.new-doctor.decline' => 'can:booking.bookings.change throttle:api person:bookings',
        'app.people.bookings.new-time.ok' => 'can:booking.bookings.change throttle:api person:bookings',
        'app.people.bookings.queue' => 'can:booking.queue.join throttle:api person:bookings',
        'app.people.bookings.queue.leave' => 'can:booking.queue.join throttle:api person:bookings',
        'app.people.bookings.show' => 'can:booking.bookings.change throttle:api person:bookings',
        'app.people.bookings.store' => 'can:booking.consults.book throttle:booking_write person:bookings',
        'app.people.bookings.voice-note.destroy' => 'can:booking.intake.fill throttle:upload person:bookings',
        'app.people.bookings.voice-note.store' => 'can:booking.intake.fill throttle:upload person:bookings',
        'app.people.danger-checks.left' => 'can:booking.danger_check.answer throttle:api person:bookings',
        'app.people.danger-checks.store' => 'can:booking.danger_check.answer throttle:danger_check person:bookings',
        'app.people.emergency' => 'can:booking.danger_check.answer throttle:api person:bookings',
        'app.people.instant' => 'can:booking.queue.join throttle:api person:bookings',
        'app.people.instant.store' => 'can:booking.queue.join throttle:booking_write person:bookings',
        'app.people.referrals.accept' => 'can:booking.referrals.consent throttle:api person:manage',
        'app.people.referrals.bookings' => 'can:booking.consults.book throttle:booking_write person:manage',
        'app.people.referrals.decline' => 'can:booking.referrals.consent throttle:api person:manage',
        'app.people.referrals.index' => 'can:booking.referrals.consent throttle:api person:manage',
        'app.people.referrals.show' => 'can:booking.referrals.consent throttle:api person:manage',
        'console.bookings.doctor-out' => 'can:booking.intake.read throttle:api can:booking.doctor_emergency.act',
        'console.bookings.doctor-out.store' => 'can:booking.intake.read throttle:api can:booking.doctor_emergency.act throttle:booking_write',
        'console.bookings.index' => 'can:booking.intake.read throttle:api',
        'console.bookings.show' => 'can:booking.intake.read throttle:api',
        'console.bookings.voice-notes.show' => 'can:booking.intake.read throttle:api signed',
        'console.consults.referral.index' => 'can:booking.referrals.create throttle:api',
        'console.consults.referral.store' => 'can:booking.referrals.create throttle:booking_write',
        'console.duty.accept' => 'throttle:api can:doctor_portal.offers.respond',
        'console.duty.board' => 'throttle:api can:doctor_portal.queue.read_own',
        'console.duty.decline' => 'throttle:api can:doctor_portal.offers.respond',
        'console.duty.finish' => 'throttle:api can:doctor_portal.offers.respond',
        'console.duty.forms.show' => 'throttle:api can:doctor_portal.queue.assign can:booking.intake.read',
        'console.duty.forms.voice-note' => 'throttle:api can:doctor_portal.queue.assign can:booking.intake.read signed',
        'console.duty.index' => 'throttle:api can:doctor_portal.queue.read_own',
        'console.duty.queue' => 'throttle:api can:doctor_portal.queue.assign',
        'console.duty.queue.back' => 'throttle:api can:doctor_portal.queue.assign',
        'console.duty.queue.not-taken-place' => 'throttle:api can:doctor_portal.queue.assign',
        'console.duty.queue.offer' => 'throttle:api can:doctor_portal.queue.assign',
        'hw.index' => 'can:accounts.assist.lookup_phone throttle:api',
        'hw.lookup' => 'can:accounts.assist.lookup_phone throttle:hw_lookup',
        'hw.patients.code' => 'can:accounts.assist.lookup_phone can:accounts.assist.register_patient throttle:otp_send',
        'hw.patients.family' => 'can:accounts.assist.lookup_phone can:accounts.assist.register_patient throttle:booking_write',
        'hw.patients.store' => 'can:accounts.assist.lookup_phone can:accounts.assist.register_patient throttle:otp_send',
        'hw.patients.verify' => 'can:accounts.assist.lookup_phone can:accounts.assist.register_patient throttle:otp_verify',
        'hw.sessions.book' => 'can:accounts.assist.lookup_phone can:booking.consults.book throttle:api',
        'hw.sessions.book.doctors' => 'can:accounts.assist.lookup_phone can:booking.doctors.search throttle:api',
        'hw.sessions.book.times' => 'can:accounts.assist.lookup_phone can:booking.doctors.search throttle:api',
        'hw.sessions.bookings.consent' => 'can:accounts.assist.lookup_phone can:calls.consult_consent.give throttle:otp_verify',
        'hw.sessions.bookings.consent.code' => 'can:accounts.assist.lookup_phone can:calls.consult_consent.give throttle:otp_send',
        'hw.sessions.bookings.intake' => 'can:accounts.assist.lookup_phone can:booking.intake.fill throttle:api',
        'hw.sessions.bookings.show' => 'can:accounts.assist.lookup_phone can:booking.consults.book throttle:api',
        'hw.sessions.bookings.store' => 'can:accounts.assist.lookup_phone can:booking.consults.book throttle:booking_write',
        'hw.sessions.code' => 'can:accounts.assist.lookup_phone throttle:otp_send',
        'hw.sessions.danger-checks.left' => 'can:accounts.assist.lookup_phone can:booking.danger_check.answer throttle:api',
        'hw.sessions.danger-checks.store' => 'can:accounts.assist.lookup_phone can:booking.danger_check.answer throttle:danger_check',
        'hw.sessions.emergency' => 'can:accounts.assist.lookup_phone can:booking.danger_check.answer throttle:api',
        'hw.sessions.end' => 'can:accounts.assist.lookup_phone throttle:api',
        'hw.sessions.person' => 'can:accounts.assist.lookup_phone throttle:booking_write',
        'hw.sessions.show' => 'can:accounts.assist.lookup_phone throttle:api',
        'hw.sessions.verify' => 'can:accounts.assist.lookup_phone throttle:otp_verify',
        'hw.start-over' => 'can:accounts.assist.lookup_phone throttle:api',
    ]);
});

describe('on the website', function (): void {
    it('books, takes the yes, and leads to the page of the bank', function (): void {
        PeopleFixtures::web($this->user);
        PeopleFixtures::form('post', $this->base, wp12a_sent($this->slot))->assertSessionHasNoErrors()->assertStatus(303);
        $booking = Booking::query()->sole();
        $here = "{$this->base}/{$booking->id}";

        PeopleFixtures::form('post', "{$here}/consent", ['consent' => true, 'version' => 1, 'shown_locale' => 'bn'])->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect($here);
        expect(DB::table('consults')->where('booking_id', $booking->id)->value('consent_record_id'))->not->toBeNull()
            ->and(DB::table('consent_records')->where('context', 'consult')->sole()->given_by_user_id)->toBe($this->user->id);

        PeopleFixtures::form('post', "{$here}/pay", ['use_wallet' => false, 'total' => 500], $here)->assertSessionHasNoErrors()->assertStatus(409)
            ->assertHeader('X-Inertia-Location', '/practice-bank/'.Payment::query()->sole()->id);
        expect($booking->refresh()->status)->toBe('pending_payment');
    });

    it('goes back with the words on the field when the time is gone', function (): void {
        PeopleFixtures::web($this->user);
        CalendarFixtures::hold($this->slot);
        $answer = PeopleFixtures::form('post', $this->base, wp12a_sent($this->slot))->assertStatus(303);

        expect(PeopleFixtures::errors($answer))->toHaveKey('slot')->and(Booking::query()->count())->toBe(0);
    });

    it('checks what is sent, and sells no other kind', function (array $wrong, string $field): void {
        PeopleFixtures::web($this->user);
        $answer = PeopleFixtures::form('post', $this->base, wp12a_sent($this->slot, $wrong));

        expect(PeopleFixtures::errors($answer))->toHaveKey($field)->and(Booking::query()->count())->toBe(0);
    })->with([
        'no uuid' => [['slot_id' => '1 OR 1=1'], 'slot_id'],
        'another type' => [['mode' => 'visit'], 'mode'],
        'a price below 0' => [['fee_shown_taka' => -1], 'fee_shown_taka'],
        'a follow-up' => [['kind' => 'follow_up'], 'kind'],
        'an alert' => [['kind' => 'alert_followup'], 'kind'],
    ]);

    it('is a 404 for the person of somebody else, and for a booking of another person of the same family', function (): void {
        [$stranger, $other] = BookingFixtures::signedUp();
        $booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);

        PeopleFixtures::web($stranger);
        PeopleFixtures::form('post', $this->base, wp12a_sent($this->slot))->assertNotFound();
        PeopleFixtures::form('post', "{$this->base}/{$booking->id}/pay", ['use_wallet' => false, 'total' => 500])->assertNotFound();
        PeopleFixtures::form('post', "/app/people/{$other->id}/bookings/{$booking->id}/pay", ['use_wallet' => false, 'total' => 500])->assertNotFound();

        PeopleFixtures::web($this->user);
        PeopleFixtures::form('post', "/app/people/{$child->id}/bookings/{$booking->id}/pay", ['use_wallet' => false, 'total' => 500])->assertNotFound();
        expect($booking->refresh()->status)->toBe('pending_payment');
    });

    it('lets a caregiver pay only with the scope for payments, and say yes only on behalf', function (): void {
        $booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);
        $here = "{$this->base}/{$booking->id}";
        $yes = ['consent' => true, 'version' => 1, 'shown_locale' => 'bn'];
        PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings']));
        PeopleFixtures::form('post', "{$here}/pay", ['use_wallet' => false, 'total' => 500])->assertNotFound();
        PeopleFixtures::form('post', "{$here}/consent", $yes)->assertNotFound();

        PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']));
        PeopleFixtures::form('post', "{$here}/consent", $yes)->assertSessionHasNoErrors()->assertStatus(303);
        PeopleFixtures::form('post', "{$here}/pay", ['use_wallet' => false, 'total' => 500])->assertSessionHasNoErrors()->assertStatus(409)->assertHeader('X-Inertia-Location');
        expect(DB::table('consent_records')->where('context', 'consult')->sole()->method)->toBe('caregiver_on_behalf');
    });

    it('asks for the new text when the one that was shown is not the published one', function (): void {
        $booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);
        PeopleFixtures::web($this->user);
        $answer = PeopleFixtures::form('post', "{$this->base}/{$booking->id}/consent", ['consent' => true, 'version' => 2, 'shown_locale' => 'bn']);

        expect(PeopleFixtures::errors($answer))->toHaveKey('version')->and(DB::table('consent_records')->where('context', 'consult')->count())->toBe(0);
    });
});

describe('in the app', function (): void {
    it('books for the own person, and the answers have the shape of openapi.yaml', function (): void {
        $answer = wp12a_app($this->user, 'POST', '/bookings', wp12a_sent($this->slot))->assertCreated()->assertHeader('Cache-Control');
        OpenApiAnswer::assertMatches('/bookings', 'post', $answer);
        $id = (string) $answer->json('data.id');
        expect($answer->json('data.person_id'))->toBe($this->person->id)->and($answer->json('data.status'))->toBe('pending_payment');

        OpenApiAnswer::assertMatches('/bookings/{booking}/consent', 'post', wp12a_app($this->user, 'POST', "/bookings/{$id}/consent", ['consent' => true, 'version' => 1, 'shown_locale' => 'en'])->assertCreated());
    });

    it('gives the other free times of the day when the time is taken', function (): void {
        CalendarFixtures::hold($this->slot);
        $free = BookingFixtures::slot($this->doctor, '2027-01-17 10:00');
        BookingFixtures::slot($this->doctor, '2027-01-18 10:00');
        $answer = wp12a_app($this->user, 'POST', '/bookings', wp12a_sent($this->slot))->assertStatus(409);

        OpenApiAnswer::assertMatches('/bookings', 'post', $answer);
        expect($answer->json('code'))->toBe('slot_taken')->and(array_column($answer->json('free_slots'), 'id'))->toBe([$free]);
    });

    it('makes one booking of one key, however often it is sent', function (): void {
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $sent = wp12a_sent($this->slot);
        $first = wp12a_app($this->user, 'POST', '/bookings', $sent, $key)->assertCreated();
        $again = wp12a_app($this->user, 'POST', '/bookings', $sent, $key)->assertCreated();

        expect($again->json('data.id'))->toBe($first->json('data.id'))->and(Booking::query()->count())->toBe(1);
    });

    it('is the same 404 for the booking of somebody else and for one that does not exist', function (): void {
        $booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);
        [$stranger] = BookingFixtures::signedUp();
        $theirs = wp12a_app($stranger, 'POST', "/bookings/{$booking->id}/pay", ['use_wallet' => false, 'total' => 500])->assertNotFound();
        $none = wp12a_app($stranger, 'POST', '/bookings/'.Str::uuid7().'/pay', ['use_wallet' => false, 'total' => 500])->assertNotFound();

        expect(array_diff_key($theirs->json(), array_flip(['instance', 'request_id'])))->toBe(array_diff_key($none->json(), array_flip(['instance', 'request_id'])));
    });
});
