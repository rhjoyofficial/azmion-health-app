<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\CaregiverAgreement;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\DangerGate;
use App\Modules\Booking\Support\UpcomingBookings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-12, "Every real query and its index": the queries as the code sends them, not copies of them. With `enable_seqscan = off`
 * PostgreSQL reads a whole table only where no index can serve.
 */

/** The tables that grow with every patient. */
const WP12_GROWING = ['bookings', 'booking_status_history', 'slots', 'danger_sign_checks', 'consent_records', 'caregiver_links', 'access_grants', 'consults', 'persons', 'users'];

/** @return list<string> the plans of what $run asks the database, and in which a growing table is read as a whole */
function wp12_wholeTables(Closure $run, int &$asked): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    DB::statement('SET LOCAL enable_seqscan = off');
    $found = [];
    foreach ($queries as $query) {
        if (preg_match('/^\s*(select|with)\b/i', $query['query']) !== 1) {
            continue;
        }
        $asked++;
        $plan = implode("\n", array_map(fn (object $row): string => $row->{'QUERY PLAN'}, DB::select('EXPLAIN '.$query['query'], $query['bindings'])));
        if (preg_match('/Seq Scan on ('.implode('|', WP12_GROWING).')\b/', $plan) === 1) {
            $found[] = $query['query']."\n".$plan;
        }
    }
    DB::statement('SET LOCAL enable_seqscan = on');

    return $found;
}

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->slot = BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00');
    $this->booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);
    $this->caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    app()->forgetScopedInstances();
});

it('reads no growing table as a whole', function (Closure $run): void {
    $asked = 0;

    expect(wp12_wholeTables(fn () => $run->call($this), $asked))->toBe([])->and($asked)->toBeGreaterThan(0);
})->with([
    'the list of a patient, first page' => [function (): void {
        app(BookingAccess::class)->visible($this->caregiver, $this->person->id)->orderByDesc('created_at')->orderByDesc('id')->limit(21)->get();
    }],
    'the clear check that counts' => [function (): void {
        app(DangerGate::class)->clearCheck($this->person->id, $this->user->id);
    }],
    'the gate of a check that was sent' => [function (): void {
        app(DangerGate::class)->pass($this->person->id, $this->user->id, BookingFixtures::clearCheck($this->user, $this->person->id));
    }],
    'another consult at that time' => [function (): void {
        app(UpcomingBookings::class)->clashes($this->person->id, $this->slot);
    }],
    'the unpaid and the lapsed of a login' => [function (): void {
        app(UpcomingBookings::class)->unpaidOf($this->user->id);
        app(UpcomingBookings::class)->mayHoldAgainAt($this->user->id, 5);
    }],
    'what is ahead for a person' => [function (): void {
        app(UpcomingBookings::class)->hasAny($this->person->id);
        app(UpcomingBookings::class)->between($this->clock->now(), $this->clock->now()->addDay());
    }],
    'the text a caregiver link was agreed to on' => [function (): void {
        app(CaregiverAgreement::class)->covers($this->caregiver->id, $this->person->id, CaregiverAgreement::CONSULT_FORM);
        app(CaregiverAgreement::class)->among([$this->booking->id], CaregiverAgreement::CONSULT_FORM);
    }],
    'who else reads the form, and who booked' => [function (): void {
        app(BookingParts::class)->readers($this->user, $this->booking);
        app(BookingParts::class)->bookedByOf($this->user, [$this->booking]);
    }],
]);

it('sees a question that no index serves', function (): void {
    $asked = 0;
    $found = wp12_wholeTables(fn () => DB::table('bookings')->where('fee_taka', 1)->get(), $asked);

    expect($found)->toHaveCount(1)->and($asked)->toBe(1);
});
