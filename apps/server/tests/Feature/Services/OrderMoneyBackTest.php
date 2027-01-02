<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Refunds\SettleSaleDebts;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Refund;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\MoneyOfOrders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BookingFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\ServiceFixtures as Svc;
use Tests\Support\ServicePagesContract;

uses(RefreshDatabase::class);

/*
 * The money that goes back for an order, in the words of the payment: 300 of the 550 came from the wallet and is there at once, 250 wait for
 * the bank. While they wait the order may not say "has been sent back", and it says of each part what the page of the payment says.
 */

beforeEach(function (): void {
    $this->clock = Svc::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    Pay::wallet($this->user->id, 300);
    $this->order = Svc::unpaid($this->user, $this->person->id, 550);
    Svc::paid($this->user, $this->order->id, 250, useWallet: true);
    $this->end = function (int $bp = 10000): void {
        ServiceOrder::query()->whereKey($this->order->id)->update(['status' => 'cancelled', 'refund_bp' => $bp, 'refund_reason' => 'order_cancelled', 'refund_decided_at' => Svc::now()]);
        app(SettleSaleDebts::class)->handle($this->order->id);
        Pay::commitChecks();
    };
    /** @return array<string, mixed> */
    $this->open = function (string $path): array {
        app()->forgetScopedInstances();
        PeopleFixtures::web($this->user);

        return PeopleFixtures::page($path)[1];
    };
    $this->page = "/app/people/{$this->person->id}/orders";
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('says "sent" only when all of it has arrived, and until then the same as the page of the payment', function (): void {
    ($this->end)();
    $shown = ($this->open)("{$this->page}/{$this->order->id}");
    $paid = ($this->open)('/app/payments/'.Checkout::query()->sole()->id)['refunds'];

    expect($this->order->refresh()->refund_settled_at)->not->toBeNull()
        ->and(ServicePagesContract::mismatches('patient/orders/show', $shown))->toBe([])
        ->and($shown['order']['moneyBack'])->toBe('on_its_way')
        ->and($shown['refunds'])->toHaveCount(1)
        ->and($shown['refunds'][0])->toMatchArray(['status' => 'approved', 'backTaka' => 550, 'walletTaka' => 300, 'doneAt' => null])
        ->and(array_diff_key($shown['refunds'][0], ['leavesAt' => 1, 'toWalletUrl' => 1]))->toBe(array_diff_key($paid[0], ['leavesAt' => 1, 'toWalletUrl' => 1]))
        ->and(($this->open)($this->page)['orders']['data'][0]['order']['moneyBack'])->toBe('on_its_way');

    Back::play(PracticeRefund::Refunded);
    $this->clock->advance('10 minutes');
    Back::due();
    expect(Refund::query()->sole()->status)->toBe('initiated')->and(($this->open)($this->page)['orders']['data'][0]['order']['moneyBack'])->toBe('on_its_way');

    $this->clock->advance('6 hours');
    Back::due();
    $shown = ($this->open)("{$this->page}/{$this->order->id}");
    expect(Refund::query()->sole()->status)->toBe('succeeded')->and($shown['order']['moneyBack'])->toBe('sent')->and($shown['refunds'][0]['doneAt'])->not->toBeNull();
});

it('says nothing of money when nothing goes back, and "on its way" before the money side has looked', function (): void {
    $of = fn (): ?string => app(MoneyOfOrders::class)->of([$this->order->refresh()])[$this->order->id];
    expect($of())->toBeNull();

    ServiceOrder::query()->whereKey($this->order->id)->update(['status' => 'cancelled', 'refund_bp' => 10000, 'refund_reason' => 'order_cancelled', 'refund_decided_at' => Svc::now()]);
    expect($of())->toBe('on_its_way');
});

it('tells how it was paid to the login that paid and to nobody else of the family', function (): void {
    ($this->end)();
    $helper = BookingFixtures::caregiver($this->person, ['bookings']);
    $this->user = $helper;
    $shown = ($this->open)("{$this->page}/{$this->order->id}");

    expect($shown['order']['moneyBack'])->toBe('on_its_way')->and($shown['refunds'])->toBe([]);
});
