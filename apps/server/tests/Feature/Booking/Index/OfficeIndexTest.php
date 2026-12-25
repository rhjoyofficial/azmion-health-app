<?php

declare(strict_types=1);

use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * The lists of the office and of the doctor read an index and never the whole table (plan-WP-12, "Indexes"). The questions are the
 * ones the pages really send, caught on the way to the database.
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT']);
    OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-17 09:00');
});

/** The plans of every question of this page that begins with the table `bookings`. */
function wp12a_d_plans(string $url, array $headers = []): string
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    OfficeFixtures::visit($url, $headers)->assertOk();
    $asked = array_filter(DB::getQueryLog(), fn (array $one): bool => preg_match('/^select .* from "bookings"/i', $one['query']) === 1);
    DB::disableQueryLog();
    expect($asked)->not->toBe([]);
    foreach (['bookings', 'slots', 'users', 'consults'] as $table) {
        DB::statement("ANALYZE {$table}");
    }
    DB::statement('SET LOCAL enable_seqscan = off');
    DB::statement('SET LOCAL enable_sort = off');

    return implode("\n\n", array_map(fn (array $one): string => $one['query']."\n".collect(DB::select('EXPLAIN '.$one['query'], $one['bindings']))
        ->map(fn (object $row): string => $row->{'QUERY PLAN'})->implode("\n"), $asked));
}

it('reads the day of the office from its index', function (): void {
    OfficeFixtures::signIn(OfficeFixtures::office());

    expect(wp12a_d_plans('/admin/bookings?filter[day]=2027-01-17'))->toContain('bookings_office_index')->not->toContain('Seq Scan on bookings');
});

it('reads the call list and a search without the whole table', function (): void {
    $booking = DB::table('bookings')->first();
    DB::table('slots')->where('id', $booking->slot_id)->update(['release_to' => 'blocked']);
    CalendarFixtures::exception($this->doctor->id, 'leave', '2027-01-17 08:00', '2027-01-17 12:00');
    OfficeFixtures::signIn(OfficeFixtures::office());

    expect(wp12a_d_plans('/admin/bookings?filter[doctor_out]=1'))->not->toContain('Seq Scan on bookings')
        ->and(wp12a_d_plans('/admin/bookings', [OfficeFixtures::SEARCH => $booking->number]))->toContain('bookings_number_unique')->not->toContain('Seq Scan on bookings')
        ->and(wp12a_d_plans('/admin/bookings', [OfficeFixtures::SEARCH => rawurlencode((string) $this->user->refresh()->phone_enc)]))->not->toContain('Seq Scan on bookings');
});

it('reads the day of a doctor from an index of the doctor', function (): void {
    OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);
    $plans = wp12a_d_plans('/console/bookings?day=2027-01-17');

    expect($plans)->not->toContain('Seq Scan on bookings')->and($plans)->toMatch('/bookings_(doctor|office)\w*_index/');
});
