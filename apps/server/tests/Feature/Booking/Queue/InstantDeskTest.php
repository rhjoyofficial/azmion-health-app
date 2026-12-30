<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Support\InstantDesk;
use App\Modules\Booking\Support\InstantState;
use App\Modules\Booking\Support\WaitEstimate;
use App\Modules\Payments\Contracts\FeeLookup;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * What is said before anybody pays (plan-WP-12 decisions 34, 35 and 37): is a doctor there, about how long, and the price. And
 * `queue:close`, the way back of 12b.
 */

beforeEach(function (): void {
    $this->clock = Q::boot();
    Queue::fake();
    BookingFixtures::shop();
    $this->doctor = RosterFixtures::doctor();
});

function w12b_desk(int $priority = 0): InstantState
{
    app()->forgetScopedInstances();

    return app(InstantDesk::class)->state($priority);
}

/** The setting that speaks until there are 50 consults, and the longest wait that is sold. */
function w12b_minutes(string $key): int
{
    return app(SettingsService::class)->int("queue.instant.{$key}");
}

it('is closed without a shift and names the next one', function (): void {
    expect(w12b_desk()->word)->toBe('closed')->and(w12b_desk()->opensAt)->toBeNull();
    $shift = Q::shift($this->doctor);
    DB::table('duty_shifts')->where('id', $shift->id)->update(['starts_at' => now()->addHours(2), 'ends_at' => now()->addHours(6)]);
    expect(w12b_desk()->word)->toBe('closed')->and(w12b_desk()->opensAt?->equalTo(now()->addHours(2)))->toBeTrue();
});

it('has no doctor while everybody is away, and is open again with the first one', function (): void {
    $shift = Q::shift($this->doctor);
    Q::seats($shift, 'away');
    expect(w12b_desk()->word)->toBe('no_doctor')->and(w12b_desk()->waitMinutes)->toBeNull();
    // A doctor with a patient is there: the next one waits for them.
    Q::seats($shift, 'busy');
    expect(w12b_desk()->word)->toBe('open')->and(w12b_desk()->waitMinutes)->toBe(w12b_minutes('typical_minutes'));
});

it('sells no wait that is longer than the money is safe, but lets a danger sign in', function (): void {
    Q::shift($this->doctor);
    $fits = intdiv(w12b_minutes('max_wait_minutes'), w12b_minutes('typical_minutes'));
    for ($i = 0; $i < $fits - 1; $i++) {
        Q::inLine();
    }
    expect(w12b_desk()->word)->toBe('open');
    Q::inLine();
    expect(w12b_desk()->word)->toBe('busy')->and(w12b_desk(InstantDesk::DANGER)->word)->toBe('open')
        ->and(w12b_desk(InstantDesk::DANGER)->waitMinutes)->toBe(w12b_minutes('typical_minutes'));
});

it('shares the wait between the doctors, and learns from fifty consults', function (): void {
    $wait = app(WaitEstimate::class);
    $typical = w12b_minutes('typical_minutes');
    expect($wait->minutes(3, 2))->toBe((int) ceil(4 * $typical / 2));

    $done = function (int $minutes, int $times): void {
        for ($i = 0; $i < $times; $i++) {
            $entry = Q::entry(Q::inLine());
            DB::table('queue_entries')->where('id', $entry->id)->update(['status' => 'done', 'assigned_doctor_id' => test()->doctor->id, 'duty_shift_id' => test()->shiftId,
                'assigned_at' => now()->subMinutes($minutes), 'assigned_how' => 'offer_accepted', 'ended_at' => now()]);
        }
    };
    $this->shiftId = Q::shift($this->doctor)->id;
    $done(4, 49);
    expect($wait->minutes(0, 1))->toBe($typical);
    $done(4, 1);
    expect($wait->minutes(0, 1))->toBe(4);
    // One that lasted for hours does not move the middle.
    $done(600, 1);
    expect($wait->minutes(0, 1))->toBe(4);
});

it('takes the price of the speciality and never that of one doctor', function (): void {
    $quote = fn () => app(FeeLookup::class)->forSpeciality(Q::gp(), 'instant', 'video', CarbonImmutable::now());
    CalendarFixtures::fee(Q::gp(), 'video', ['booking_kind' => 'instant', 'fee_taka' => 900, 'doctor_id' => $this->doctor->id]);
    expect($quote())->toBeNull();
    Q::price();
    expect($quote()?->feeTaka)->toBe(Q::FEE);
});

it('queue:close ends the wait of everybody, owes the whole fee and leaves a patient with their doctor', function (): void {
    Q::shift($this->doctor);
    $with = Q::inLine();
    Q::tick();
    app(AcceptOffer::class)->handle(Q::login($this->doctor), Q::entry($with)->id);
    $waiting = [Q::inLine(), Q::inLine()];

    $this->artisan('queue:close', ['--force' => true])->expectsOutputToContain('Ended: 2.')
        ->expectsOutputToContain('New patients can still join until the shift ends.')->assertSuccessful();
    foreach ($waiting as $booking) {
        expect(Q::state($booking)[0])->toBe('cancelled')->and(DB::table('bookings')->where('id', $booking->id)->value('refund_bp'))->toBe(10000);
    }
    expect(Q::state($with)[0])->toBe('assigned');
    $this->artisan('queue:close', ['--force' => true])->expectsOutputToContain('Ended: 0.')->assertSuccessful();
});
