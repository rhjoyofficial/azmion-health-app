<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Payments\Actions\Refunds\SettleSaleDebts;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Services\Support\OrderMoves;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;
use Tests\Support\ServiceFixtures as Svc;

/*
 * The races of an order at a partner (plan-WP-22 "Lock order"): two connections that commit, at READ COMMITTED and at REPEATABLE READ.
 * A price that is fixed is the sum of its lines, money that comes for a cancelled order goes back, and one debt is one refund.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->user, $this->order] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        [$user, $person] = BookingFixtures::patient();

        return [$user, Svc::unpaid($user, $person->id)];
    });
    $this->cancel = function (): bool {
        $order = app(OrderMoves::class)->hold($this->order->id);
        if ($order?->status !== 'requested') {
            return false;
        }
        $order->update(['status' => 'cancelled', ...($order->checkout_id === null ? [] : ['refund_bp' => 10000, 'refund_reason' => 'order_cancelled', 'refund_decided_at' => Svc::now()])]);

        return true;
    };
    $this->settle = function (): bool {
        app()->forgetScopedInstances();

        return app(SettleSaleDebts::class)->handle($this->order->id);
    };
    $this->end = fn (): array => $this->pair->on(fn (): array => [$this->order->refresh()->status, Pay::refunds(), Pay::balances()]);
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('the money comes while the patient cancels: it goes back whole, whoever was first', function (string $level, bool $paidFirst): void {
    $id = $this->pair->on(function (): string {
        $id = (string) Svc::start($this->user, $this->order->id, 1000)->paymentId;
        Pay::press($id);

        return $id;
    });
    $pays = static fn (): string => Pay::check($id)->status;
    $answer = $paidFirst ? $this->pair->raceThenAgain($level, $pays, $this->cancel) : $this->pair->raceThenAgain($level, $this->cancel, $pays);
    expect($answer)->toBe(['waited' => true, 'value' => $paidFirst ? true : 'paid', 'error' => null]);

    $this->pair->on($this->settle);
    expect(($this->end)())->toBe(['cancelled', [[$paidFirst ? 'order_cancelled' : 'hold_expired_paid', 'approved', 1000, 0, 1000]], [1100 => 1000, 2210 => 1000]]);
})->with(RacePair::LEVELS)->with(['paid first' => true, 'cancelled first' => false]);

it('two workers settle one debt: one refund', function (string $level): void {
    $this->pair->on(fn () => Svc::paid($this->user, $this->order->id, 1000));
    $this->pair->on($this->cancel);

    expect($this->pair->raceThenAgain($level, $this->settle, $this->settle))->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and(($this->end)())->toBe(['cancelled', [['order_cancelled', 'approved', 1000, 0, 1000]], [1100 => 1000, 2210 => 1000]])
        ->and($this->pair->on(fn (): int => Checkout::query()->sole()->refunded_taka))->toBe(1000);
})->with(RacePair::LEVELS);

it('a line that comes while the price is being fixed is refused, so the total stays the sum of the lines', function (string $level): void {
    [$order, $more] = $this->pair->committed(function (): array {
        $order = ServiceOrder::factory()->create(['total_taka' => 300]);
        ServiceOrderItem::factory()->create(['order_id' => $order->id]);

        return [$order, PartnerService::factory()->create(['partner_id' => $order->partner_id])];
    });
    $fixes = static fn (): bool => ServiceOrder::query()->findOrFail($order->id)->update(['priced_at' => Svc::now()]);
    $adds = static fn (): string => ServiceOrderItem::factory()->create(['order_id' => $order->id, 'partner_service_id' => $more->id])->id;

    expect($this->pair->raceThenAgain($level, $fixes, $adds))->toBe(['waited' => true, 'value' => null, 'error' => '23001'])
        ->and($this->pair->on(fn (): int => (int) ServiceOrderItem::query()->where('order_id', $order->id)->sum('line_total_taka')))->toBe(300);
})->with(RacePair::LEVELS);
