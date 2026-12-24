<?php

declare(strict_types=1);

use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleData;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleRunStatus;
use App\Core\Sample\SampleTally;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Models\BookingStatusHistory;
use App\Modules\Calls\Models\Consult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-12, step 1: a sample booking that was moved and cancelled has history, and `sample:reset` can still take it away. The
 * step below is the smallest one that does it right: the children first, then the booking. BookingSample (group E) does the same.
 */

it('takes away a sample booking that was moved and cancelled, and leaves the one of a real person', function (): void {
    AccessFixtures::boot();
    $moved = function (bool $isSample): Booking {
        $booking = Booking::factory()->create(['status' => 'cancelled']);
        DB::table('persons')->where('id', $booking->person_id)->update(['is_sample' => $isSample]);
        BookingMove::factory()->create(['booking_id' => $booking->id]);
        BookingStatusHistory::factory()->create(['booking_id' => $booking->id]);
        Consult::factory()->create(['booking_id' => $booking->id, 'status' => 'cancelled']);

        return $booking;
    };
    [$sample, $real] = [$moved(true), $moved(false)];
    $step = new class implements SampleData
    {
        public function seed(SampleTally $tally): void {}

        public function reset(SampleTally $tally): void
        {
            $ids = DB::table('bookings as b')->join('persons as p', 'p.id', '=', 'b.person_id')->where('p.is_sample', true)->pluck('b.id');
            foreach (['booking_moves', 'booking_status_history', 'consults'] as $table) {
                DB::table($table)->whereIn('booking_id', $ids)->delete();
            }
            DB::table('bookings')->whereIn('id', $ids)->delete();
        }
    };
    (fn () => $this->tags[SampleMode::DATA] = [])->call(app());
    app()->instance('test.sample.bookings', $step);
    app()->tag(['test.sample.bookings'], SampleMode::DATA);

    $run = app(SampleRunner::class)->run(SampleAction::Reset);

    expect($run->status)->toBe(SampleRunStatus::Ok)
        ->and(DB::table('bookings')->pluck('id')->all())->toBe([$real->id])
        ->and(DB::table('booking_moves')->pluck('booking_id')->all())->toBe([$real->id])
        ->and(DB::table('booking_status_history')->pluck('booking_id')->all())->toBe([$real->id])
        ->and(DB::table('bookings')->where('id', $sample->id)->exists())->toBeFalse();
});
