<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\TranId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * A refund that did not arrive, or that the patient would rather have in the wallet, gets a follower (plan-WP-13 decisions 23 and 25).
 * 120 of 500 taka came from the wallet and went back there at once; 380 wait for the bank.
 */

beforeEach(function (): void {
    Pay::boot();
    Event::fake([RefundDecided::class, RefundDone::class]);
    [$this->user, $person] = BookingFixtures::signedUp();
    Pay::wallet($this->user->id, 120);
    $booking = Pay::booked($this->user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    Pay::paid($this->user, $booking->id, useWallet: true, shown: 380);
    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    $this->refund = Refund::query()->sole();
    /** What SendRefund and the answer "failed" of the bank do. */
    $this->fails = function (Refund $row): Refund {
        $row->forceFill(['status' => 'initiated', 'gateway_refund_no' => TranId::next('R')])->save();
        $row->forceFill(['status' => 'failed', 'to_send_taka' => 0])->save();

        return $row;
    };
    $this->follow = fn (Refund $old, bool $intoWallet): Refund => DB::transaction(fn (): Refund => app(OpenRefund::class)->follow($old, $intoWallet));
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('that failed is tried again for the card part alone: the wallet part was given', function (): void {
    $new = ($this->follow)(($this->fails)($this->refund), false);

    expect(Pay::refunds())->toBe([['patient_cancel', 'failed', 500, 120, 0], ['patient_cancel', 'approved', 500, 120, 380]])
        ->and($new->retry_of_id)->toBe($this->refund->id)->and($new->gateway_refund_no)->toBeNull()
        ->and(Pay::balances())->toBe([1000 => 120, 1100 => 380, 2200 => 120, 2210 => 380]);
});

it('goes into the wallet: what was owed moves there, and nothing twice', function (bool $failed): void {
    $new = ($this->follow)($failed ? ($this->fails)($this->refund) : $this->refund, true);

    expect(Pay::refunds())->toBe([['patient_cancel', $failed ? 'failed' : 'rejected', 500, 120, 0], ['patient_cancel', 'succeeded', 500, 500, 0]])
        ->and($new->journal_entry_id)->not->toBeNull()->and($new->destination)->toBe('wallet')
        ->and(Pay::balances())->toBe([1000 => 120, 1100 => 380, 2200 => 500]);
})->with(['after it failed' => true, 'before it was sent' => false]);

it('does not follow a refund that is on its way or done', function (string $status): void {
    $this->refund->forceFill(['status' => 'initiated', 'gateway_refund_no' => TranId::next('R')])->save();
    if ($status === 'succeeded') {
        $this->refund->forceFill(['status' => 'succeeded', 'to_send_taka' => 0, 'completed_at' => now()])->save();
    }
    expect(fn () => ($this->follow)($this->refund, true))->toThrow(LogicException::class);
})->with(['initiated', 'succeeded']);
