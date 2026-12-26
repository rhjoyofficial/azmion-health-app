<?php

declare(strict_types=1);

use App\Core\Http\ListQuery;
use App\Modules\Booking\Actions\Booking\ListBookings;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;

uses(RefreshDatabase::class);

/* The questions group B asks about bookings, as the code really asks them, with 2,000 bookings of other people around. */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    [$other, $otherPerson] = BookingFixtures::signedUp();
    // All of them ended, so one time can carry them all: the database asks that a booking keeps the doctor and the start of its time.
    $row = DB::table('bookings')->where('id', Booking::factory()->create(['person_id' => $otherPerson->id, 'booked_by_user_id' => $other->id, 'status' => 'cancelled'])->id)->first();
    foreach (range(1, 4) as $part) {
        DB::table('bookings')->insert(array_map(fn (int $i): array => [...(array) $row, 'id' => (string) Str::uuid7(), 'number' => sprintf('BK-9%d%05d', $part, $i)], range(1, 500)));
    }
    DB::statement('ANALYZE bookings');
});

/** The plans of the questions about bookings this work asked. @return list<string> */
function wp12a_b_plans(Closure $work): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    DB::disableQueryLog();
    $asked = array_filter(DB::getQueryLog(), fn (array $one): bool => preg_match('/^select .* from "bookings"/i', $one['query']) === 1);

    return array_values(array_map(fn (array $one): string => collect(DB::select('EXPLAIN '.$one['query'], DB::prepareBindings($one['bindings'])))->pluck('QUERY PLAN')->implode("\n"), $asked));
}

it('reads the consults of one person by the index of the person', function (string $tab): void {
    $plans = wp12a_b_plans(fn () => app(ListBookings::class)->handle($this->user, $this->person->id, $tab, ListQuery::from(Request::create('/'))));

    expect($plans)->toHaveCount(1)->and($plans[0])->toContain('Index')->toMatch('/bookings_person_index|bookings_newest_index/')->not->toContain('Seq Scan on bookings');
})->with(['upcoming', 'past']);

it('looks for doctors who cannot come without reading every booking', function (): void {
    foreach (wp12a_b_plans(fn () => app()->call([new TellPatientsDoctorIsOutJob, 'handle'])) as $plan) {
        expect($plan)->not->toContain('Seq Scan on bookings');
    }
});
