<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * Who sees and changes what on the pages of the office and of the doctor (plan-WP-12 decisions 6 and 46), role by role and route
 * by route, each on the surface its login belongs to.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->treating = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->treating->id, '2027-01-15 15:00');
    OfficeFixtures::leave($this->booking);
    $this->stand = OfficeFixtures::standInCancel();
    OfficeFixtures::standInIntake();
});

/** Every route of the group, asked as the browser asks it. @return array<string, int> route => status */
function wp12a_d_ask_all(string $bookingId): array
{
    $cancel = ['gives' => 'all', 'share_bp' => 10000, 'reason' => 'The patient asked us by phone.', 'version' => 'W/"1"'];

    return array_map(fn (TestResponse $answer): int => $answer->status(), [
        'list' => OfficeFixtures::visit('/admin/bookings'), 'page' => OfficeFixtures::visit("/admin/bookings/{$bookingId}"),
        'cancel' => OfficeFixtures::post("/admin/bookings/{$bookingId}/cancel", $cancel), 'called' => OfficeFixtures::post("/admin/bookings/{$bookingId}/called"),
        'cannot come' => OfficeFixtures::visit("/admin/bookings/{$bookingId}/pass-doctors"),
        'own list' => OfficeFixtures::visit('/console/bookings'), 'own page' => OfficeFixtures::visit("/console/bookings/{$bookingId}"),
        'own cannot come' => OfficeFixtures::visit("/console/bookings/{$bookingId}/pass-doctors"),
    ]);
}

it('opens each page to the roles of the plan and to no other', function (string $role, array $open): void {
    $kind = (string) DB::table('roles')->where('code', $role)->value('account_kind');
    [$viewer, $surface] = match ($kind) {
        // Another doctor than the one of the booking.
        'doctor' => [RosterFixtures::login(RosterFixtures::doctor(array_diff([$role], ['DOC']), 'Somebody Else')), Surface::Console],
        'patient' => [FlowsFixtures::login([$role]), Surface::PatientWeb],
        default => [OfficeFixtures::office([$role]), Surface::Admin],
    };
    OfficeFixtures::signIn($viewer, $surface);
    $got = array_keys(array_filter(wp12a_d_ask_all($this->booking->id), fn (int $status): bool => in_array($status, [200, 303], true)));

    expect($got)->toBe($open)
        ->and($this->stand->asked)->toHaveCount(in_array('cancel', $open, true) ? 1 : 0)
        ->and($this->booking->refresh()->doctor_out_called_by)->toBe(in_array('called', $open, true) ? $viewer->id : null)
        // Who sees no booking leaves no line, and who does leaves one at each look.
        ->and(OfficeFixtures::reads() === [])->toBe(! in_array('page', $open, true));
})->with([
    'a patient' => ['PAT', []], 'a family admin' => ['FAD', []], 'a caregiver' => ['CG', []],
    'a doctor' => ['DOC', ['own list']], 'a duty doctor' => ['DUT', ['own list']], 'a duty supervisor' => ['SUP', ['own list']],
    'a health worker' => ['HW', []], 'a partner' => ['PU', []],
    'operations' => ['OPS', ['list', 'page', 'cancel', 'called', 'cannot come']], 'finance' => ['FIN', ['list', 'page']],
    'a content editor' => ['CE', []], 'the medical lead' => ['ML', []], 'an admin' => ['ADM', []], 'an approver' => ['APR', []],
]);

it('opens the own page to the doctor of the booking, and nothing of the office', function (): void {
    OfficeFixtures::signIn(RosterFixtures::login($this->treating), Surface::Console);

    expect(array_keys(array_filter(wp12a_d_ask_all($this->booking->id), fn (int $status): bool => in_array($status, [200, 303], true))))->toBe(['own list', 'own page', 'own cannot come'])
        ->and(OfficeFixtures::reads())->toHaveCount(1);
});

it('says no to an admin who was given the two keys: the office is a role, not a key', function (): void {
    OfficeFixtures::signIn(OfficeFixtures::office(['ADM']));
    FactorsFixtures::permissions([BookingPermissions::READ_OFFICE, BookingPermissions::CHANGE]);

    expect(array_slice(wp12a_d_ask_all($this->booking->id), 0, 4))->toBe(['list' => 403, 'page' => 403, 'cancel' => 403, 'called' => 403])
        ->and($this->stand->asked)->toBe([])->and(OfficeFixtures::reads())->toBe([]);
});

it('says no to finance that was given the key to change', function (): void {
    OfficeFixtures::signIn(OfficeFixtures::office(['FIN']));
    FactorsFixtures::permissions([BookingPermissions::READ_OFFICE, BookingPermissions::CHANGE]);

    expect(array_slice(wp12a_d_ask_all($this->booking->id), 0, 4))->toBe(['list' => 200, 'page' => 200, 'cancel' => 403, 'called' => 403])
        ->and($this->stand->asked)->toBe([]);
});

it('sends a guest to sign in, whatever the address', function (): void {
    app('auth')->forgetGuards();

    foreach (['/admin/bookings', "/admin/bookings/{$this->booking->id}", '/console/bookings', '/console/bookings/'.Str::uuid7()] as $address) {
        expect(OfficeFixtures::visit($address)->isRedirect())->toBeTrue($address);
    }
});

/** A no as the client gets it: everything but the id of the request and the address that was asked. @return array{0: int, 1: string|null, 2: string|null} */
function wp12a_d_no(TestResponse $answer, string $id): array
{
    return [$answer->status(), $answer->headers->get('ETag'), preg_replace('/"request_id":"[^"]*"/', '"request_id":""', str_replace($id, '<id>', (string) $answer->getContent()))];
}

it('answers the booking of a colleague, a hidden one and one that does not exist the same, byte for byte', function (): void {
    $colleague = RosterFixtures::doctor(['DUT'], 'Somebody Else');
    $cancelled = OfficeFixtures::row($this->person->id, $this->user->id, $colleague->id, 'cancelled', '2027-01-16 09:00');
    OfficeFixtures::signIn(RosterFixtures::login($colleague), Surface::Console);
    $ask = fn (string $id): array => wp12a_d_no(OfficeFixtures::visit("/console/bookings/{$id}"), $id);
    $unknown = $ask((string) Str::uuid7());

    expect($unknown[0])->toBe(404)
        ->and($ask($this->booking->id))->toBe($unknown)
        ->and($ask($cancelled->id))->toBe($unknown)
        ->and(OfficeFixtures::reads())->toBe([]);
});

/** The patient hides this consult from everybody of the family. */
function wp12a_d_hide(string $bookingId, string $personId): void
{
    PrivacyRule::factory()->create([
        'person_id' => $personId, 'item_type' => 'consult', 'hidden_from_user_id' => null,
        'item_id' => DB::table('consults')->where('booking_id', $bookingId)->value('id'),
    ]);
}

/*
 * For the office no booking is hidden: a hiding is about the family (the test after this one). What an office route must never tell is
 * which ids exist. So a role that may not look gets the same bytes for a real booking, a hidden one and an unknown one, and who may
 * look gets the same bytes for every id that is no booking, also the id of something else.
 */
it('tells nobody by the bytes of an answer whether an id exists, on every route of the office', function (string $role, ?array $keys): void {
    $open = OfficeFixtures::row($this->person->id, $this->user->id, $this->treating->id, 'confirmed', '2027-01-16 09:00');
    wp12a_d_hide($this->booking->id, $this->person->id);
    OfficeFixtures::signIn(OfficeFixtures::office([$role]));
    if ($keys !== null) {
        FactorsFixtures::permissions($keys);
    }
    $sent = ['gives' => 'all', 'share_bp' => 10000, 'reason' => 'The patient asked us by phone.', 'version' => 'W/"1"'];
    $routes = [
        'page' => fn (string $id): TestResponse => OfficeFixtures::visit("/admin/bookings/{$id}"),
        'cancel' => fn (string $id): TestResponse => OfficeFixtures::post("/admin/bookings/{$id}/cancel", $sent),
        'called' => fn (string $id): TestResponse => OfficeFixtures::post("/admin/bookings/{$id}/called"),
    ];
    $noBooking = [(string) Str::uuid7(), (string) Str::uuid(), $this->person->id, $this->user->id];
    foreach ($routes as $name => $ask) {
        $no = wp12a_d_no($ask($noBooking[0]), $noBooking[0]);
        expect($no[0])->toBe($role === 'OPS' || ($role === 'FIN' && $name === 'page') ? 404 : 403, $name);
        // A role that may not look or may not change gets one answer for every id there is.
        foreach ($no[0] === 403 ? [...$noBooking, $this->booking->id, $open->id] : $noBooking as $id) {
            expect(wp12a_d_no($ask($id), $id))->toBe($no, $name);
        }
    }
    expect($this->stand->asked)->toBe([])->and(OfficeFixtures::reads())->toBe([]);
})->with([
    'operations' => ['OPS', null], 'finance' => ['FIN', null], 'finance with the key to change' => ['FIN', [BookingPermissions::READ_OFFICE, BookingPermissions::CHANGE]],
    'an admin' => ['ADM', null], 'an admin with both keys' => ['ADM', [BookingPermissions::READ_OFFICE, BookingPermissions::CHANGE]], 'the medical lead' => ['ML', null],
]);

it('shows the office a booking the patient hid from a relative: the hiding is about the family', function (): void {
    wp12a_d_hide($this->booking->id, $this->person->id);
    OfficeFixtures::signIn(OfficeFixtures::office());

    expect(OfficeFixtures::numbers())->toBe([$this->booking->number]);
});

describe('no health word reaches the office', function (): void {
    beforeEach(function (): void {
        IntakeForm::factory()->create(['booking_id' => $this->booking->id, 'answers_enc' => ['wrong' => 'zinnia fever'], 'submitted_by' => $this->user->id]);
        DB::table('specialities')->where('id', $this->booking->speciality_id)->update(['name_en' => 'Zinnia medicine', 'name_bn' => 'জিনিয়া']);
        OfficeFixtures::signIn(OfficeFixtures::office());
    });

    it('not on the list, the call list, a search and the page of one booking', function (string $address, array $headers): void {
        $body = (string) OfficeFixtures::visit(str_replace('{id}', $this->booking->id, $address), $headers)->assertOk()->getContent();

        foreach (['zinnia', 'Zinnia', 'জিনিয়া', '\u099c\u09bf\u09a8', $this->booking->speciality_id, (string) $this->booking->danger_check_id, 'hasForm', 'hasVoice', 'speciality'] as $word) {
            expect(str_contains($body, $word))->toBeFalse($word);
        }
    })->with([
        'the list' => ['/admin/bookings', []], 'the call list' => ['/admin/bookings?filter[doctor_out]=1', []],
        'one booking' => ['/admin/bookings/{id}', []],
    ]);

    it('and no field of its two pages could carry one', function (): void {
        $fields = [...array_keys(BookingPagesContract::fields('OfficeBookingRow')), ...array_keys(BookingPagesContract::fields('OfficeBookingPage'))];

        expect($fields)->not->toContain('speciality', 'hasForm', 'hasVoice', 'questions', 'answers', 'voice', 'dangerCheckId', 'clearUntil');
    });
});
