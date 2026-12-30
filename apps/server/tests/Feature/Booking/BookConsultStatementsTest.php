<?php

declare(strict_types=1);

use App\Modules\Booking\Actions\Booking\BookConsult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;

uses(RefreshDatabase::class);

/*
 * How many statements one booking asks (speed package). It was 62; 34 of them read settings, two for each reading. Under load every
 * statement waits for the database, so the number is what makes 50 bookings in one second slow or fast (verify-WP-12.md).
 *
 * The number is exact. It may change when a booking has to ask something NEW: then change it here in the commit that adds the
 * question, and say in the message what is asked. It must not grow because a setting is read that nobody named (see
 * SettingsService::readAhead) or because an answer is asked a second time.
 *
 * Two answers ARE asked twice, and must be: is the sign-up consent of the person current (the texts, and what the person said to
 * them). Between the first asking and the writing of the consult stands the wait for the slot, as long as somebody else holds it. A
 * text published in that time makes the consent due, and the AI may not listen. Handing the first answer on saved these two
 * statements once and turned that no into a yes (Wp12BookingWaitTest). Do not save them.
 */
const BOOKING_STATEMENTS = 37;

it('asks exactly as many statements as it needs, and only the consent twice, before and after the wait for the slot', function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [$user, $person] = BookingFixtures::signedUp();
    $order = BookingFixtures::order($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    app()->forgetScopedInstances();
    $book = app(BookConsult::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $book->handle($user, $person->id, $order);
    $asked = array_map(fn (array $one): string => $one['query'].' '.json_encode($one['bindings']), DB::getQueryLog());
    DB::disableQueryLog();

    $again = array_filter(array_count_values($asked), fn (int $times): bool => $times > 1);
    $twice = [];
    foreach ($again as $one => $times) {
        $twice[preg_match('/ from "(\w+)"/', $one, $table) === 1 ? $table[1] : $one] = $times;
    }
    ksort($twice);
    $settings = array_filter($asked, fn (string $one): bool => str_contains($one, 'setting_'));

    expect($twice)->toBe(['consent_current' => 2, 'consent_documents' => 2])
        // Before the transaction, both from the cache on a server: has the office paused paying (WP-13a), and sample mode. Then the two
        // times the booking names what it needs, and the share of the platform, which FeeLookup reads for itself with fresh() because
        // it is money.
        ->and($settings)->toHaveCount(5)
        ->and($asked)->toHaveCount(BOOKING_STATEMENTS);
});
