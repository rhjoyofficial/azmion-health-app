<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\EarningHolds;
use App\Modules\Payments\Models\DoctorEarning;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PayFixtures as Pay;

/*
 * When a doctor's share is ready to withdraw (plan-WP-13 decision 37, P13): seven days after the consult is over and the office has said how the
 * service was, or after a no-show of the patient or a late cancel. No debt open, nobody holds it. The clock stands at noon of 15 January 2027.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::patient();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    Pay::paid($this->user, $this->booking->id);
    $this->earning = fn (): DoctorEarning => DoctorEarning::query()->where('booking_id', $this->booking->id)->sole();
    /** What the daily job makes of it at this moment (UTC). */
    $this->at = function (string $moment): array {
        $this->clock->set($moment);
        Earn::release();

        return Earn::books($this->doctor);
    };
});

it('releases the share seven days after the end of the consult, once', function (): void {
    Earn::over($this->booking, '2027-01-17 03:20:00+00');

    expect(($this->at)('2027-01-17 04:00:00'))->toBe([400, 0, 0])
        ->and(($this->earning)()->release_at?->toIso8601ZuluString())->toBe('2027-01-24T03:20:00Z')
        ->and(($this->at)('2027-01-24 03:19:59'))->toBe([400, 0, 0])
        ->and(($this->at)('2027-01-24 03:20:00'))->toBe([0, 400, 0])
        ->and(($this->at)('2027-01-25 03:20:00'))->toBe([0, 400, 0])
        ->and(($this->earning)()->released_at?->toIso8601ZuluString())->toBe('2027-01-24T03:20:00Z')
        ->and(DB::table('journal_entries')->where('kind', 'earnings_released')->count())->toBe(1);
});

it('waits as long as the office has not said how the service was, however long ago the call was', function (): void {
    Earn::over($this->booking, '2027-01-17 03:20:00+00', null);

    expect(($this->at)('2027-03-01 03:00:00'))->toBe([400, 0, 0])->and(($this->earning)()->release_at)->toBeNull();
});

it('counts the days from the start of a consult to which the patient did not come', function (): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'no_show_patient']);

    expect(($this->at)('2027-01-24 02:59:59'))->toBe([400, 0, 0])->and(($this->at)('2027-01-24 03:00:00'))->toBe([0, 400, 0]);
});

it('releases nothing when the doctor did not come, whatever the consult says', function (): void {
    Earn::over($this->booking, '2027-01-17 03:20:00+00');
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'no_show_doctor']);

    expect(($this->at)('2027-03-01 03:00:00'))->toBe([400, 0, 0]);
});

it('releases what a late cancel left, seven days after the cancel, and only once the refund is settled', function (): void {
    // Seven hours before the start: half goes back.
    $this->clock->set('2027-01-16 20:00:00');
    app()->forgetScopedInstances();
    MyBookingFixtures::cancel($this->user, $this->booking->id, 5000, 'wallet');
    $left = (int) (400 * (10000 - (int) DB::table('bookings')->where('id', $this->booking->id)->value('refund_bp')) / 10000);

    // The debt is not settled: the share waits, although its day has come.
    expect(($this->at)('2027-01-24 02:00:00'))->toBe([400, 0, 0]);
    app(SettleBookingDebts::class)->handle($this->booking->id);
    expect($left)->toBeGreaterThan(0)->toBeLessThan(400)->and(($this->at)('2027-01-24 03:00:00'))->toBe([0, $left, 0]);
});

it('holds the share while somebody holds the consult, and lets it go after that', function (): void {
    Earn::over($this->booking, '2027-01-17 03:20:00+00');
    $held = true;
    app()->bind(EarningHolds::class, function () use (&$held): EarningHolds {
        return new class($held) implements EarningHolds
        {
            public function __construct(private readonly bool $held) {}

            public function of(string $bookingId): bool
            {
                return $this->held;
            }
        };
    });

    expect(($this->at)('2027-01-25 00:00:00'))->toBe([400, 0, 0]);
    $held = false;
    expect(($this->at)('2027-01-26 00:00:00'))->toBe([0, 400, 0]);
});

it('closes a share of which nothing is left without an entry', function (): void {
    Earn::over($this->booking, '2027-01-17 03:20:00+00');
    ($this->at)('2027-01-18 00:00:00');
    DB::table('doctor_earnings')->where('booking_id', $this->booking->id)->update(['clawed_back_taka' => 400]);

    ($this->at)('2027-01-25 00:00:00');

    expect(($this->earning)()->released_at)->not->toBeNull()->and(($this->earning)()->released_entry_id)->toBeNull()
        ->and(DB::table('journal_entries')->where('kind', 'earnings_released')->exists())->toBeFalse();
});

it('closes a share of nothing, as a pass to a doctor who earns nothing leaves one', function (): void {
    Earn::over($this->booking, '2027-01-17 03:20:00+00');
    $second = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
    Earn::over($second, '2027-01-17 03:20:00+00');
    $none = DoctorEarning::factory()->create(['booking_id' => $second->id, 'doctor_id' => $this->doctor, 'share_taka' => 0, 'base_taka' => 0, 'posted_entry_id' => null, 'release_at' => '2027-01-24 03:20:00+00']);

    expect(($this->at)('2027-01-25 03:20:00'))->toBe([0, 400, 0])->and($none->refresh()->released_at)->not->toBeNull()->and($none->released_entry_id)->toBeNull();
});

it('takes the days from the setting at the time the share gets its day', function (): void {
    Pay::set('payouts.earnings_hold_days', 2);
    Earn::over($this->booking, '2027-01-17 03:20:00+00');

    expect(($this->at)('2027-01-19 03:20:00'))->toBe([0, 400, 0]);
});

it('goes on after a share that fails', function (): void {
    $other = CalendarFixtures::doctor();
    $second = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($other, '2027-01-18 09:00'));
    Pay::paid($this->user, $second->id);
    Earn::over($this->booking, '2027-01-17 03:20:00+00');
    Earn::over($second, '2027-01-18 03:20:00+00');
    $firstId = $this->booking->id;
    app()->bind(EarningHolds::class, fn (): EarningHolds => new class($firstId) implements EarningHolds
    {
        public function __construct(private readonly string $broken) {}

        public function of(string $bookingId): bool
        {
            return $bookingId === $this->broken ? throw new RuntimeException('the complaints do not answer') : false;
        }
    });

    expect(($this->at)('2027-01-26 00:00:00'))->toBe([400, 0, 0])->and(Earn::books($other))->toBe([0, 400, 0]);
});
