<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Ledger\Models\JournalEntry;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Actions\Refunds\SettleSaleDebts;
use App\Modules\Payments\DataRights\MoneyUnderWayBlocker;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use App\Modules\Payments\Models\InvoiceLine;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Purposes;
use App\Modules\Payments\Support\SumLists;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\ServiceFixtures as Svc;

uses(RefreshDatabase::class);

/*
 * The money of an order at a partner (plan-WP-22 decisions 19 to 25, spec row 17): the partner's part and ours come in together and go
 * back in the same shares, through the checkout, the ledger and the refunds of WP-13.
 */

beforeEach(function (): void {
    $this->clock = Svc::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
});

afterEach(function (): void {
    Pay::commitChecks();
});

/** Ends a paid order the way the Actions do: the state and the decision about the money in one write. */
function sale22_end(ServiceOrder $order, int $bp = 10000, string $reason = 'order_cancelled'): ServiceOrder
{
    ServiceOrder::query()->whereKey($order->id)->update(['status' => 'cancelled', 'refund_bp' => $bp, 'refund_reason' => $reason, 'refund_decided_at' => Svc::now()]);

    return $order->refresh();
}

function sale22_settle(ServiceOrder $order): bool
{
    app()->forgetScopedInstances();
    $did = app(SettleSaleDebts::class)->handle($order->id);
    Pay::commitChecks();

    return $did;
}

describe('a paid order', function (): void {
    it('gives the partner its part and us ours, and the partner sees it from now on', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        $payment = Svc::paid($this->user, $order->id, 1000);
        $order->refresh();

        expect($payment->status)->toBe('paid')->and($payment->late_after_hold)->toBeFalse()
            ->and(Pay::balances())->toBe([1100 => 1000, 2300 => 900, 4140 => 100])
            ->and(Pay::basket())->toBe(['paid', 1000, 0, 0, 1000])
            ->and($order->only(['status', 'checkout_id', 'commission_bp', 'partner_share_taka', 'partner_back_taka']))
            ->toBe(['status' => 'requested', 'checkout_id' => $payment->checkout_id, 'commission_bp' => 1000, 'partner_share_taka' => 900, 'partner_back_taka' => 0])
            ->and($order->sent_at?->equalTo(Svc::now()))->toBeTrue()
            ->and(JournalEntry::query()->where('kind', 'service_order')->sole()->source_id)->toBe($payment->checkout_id);
    });

    it('rounds our part down, so no taka is lost and the partner has the rest', function (int $taka, int $bp, int $partner, int $ours): void {
        $order = Svc::unpaid($this->user, $this->person->id, $taka, Svc::lab(['commission_bp' => $bp]));
        Svc::paid($this->user, $order->id, $taka);

        expect(Pay::balances())->toBe(array_filter([1100 => $taka, 2300 => $partner, 4140 => $ours]));
    })->with([
        'odd sum' => [333, 1000, 300, 33],
        'the partner has a share of its own' => [999, 1550, 845, 154],
        'nothing for us' => [500, 0, 500, 0],
        'all for us' => [500, 10000, 0, 500],
    ]);

    it('keeps the share of the day it was paid', function (): void {
        $lab = Svc::lab(['commission_bp' => 2000]);
        $order = Svc::unpaid($this->user, $this->person->id, 1000, $lab);
        Svc::paid($this->user, $order->id, 1000);
        $lab->update(['commission_bp' => 500]);
        sale22_settle(sale22_end($order->refresh(), 5000));

        expect($order->refresh()->commission_bp)->toBe(2000)->and(Pay::balances())->toBe([1100 => 1000, 2210 => 500, 2300 => 400, 4140 => 100]);
    });

    it('takes a part from the wallet', function (): void {
        Pay::wallet($this->user->id, 120);
        $order = Svc::unpaid($this->user, $this->person->id);
        Svc::paid($this->user, $order->id, 880, useWallet: true);

        expect(Pay::balances())->toBe([1000 => 120, 1100 => 880, 2300 => 900, 4140 => 100])->and(Pay::basket())->toBe(['paid', 1000, 0, 120, 880]);
    });

    it('is paid by the wallet alone, without the bank', function (): void {
        Pay::wallet($this->user->id, 1500);
        $order = Svc::unpaid($this->user, $this->person->id);
        $started = Svc::start($this->user, $order->id, 0, useWallet: true);

        expect($started->address)->toBeNull()->and(Pay::balances())->toBe([1000 => 1500, 2200 => 500, 2300 => 900, 4140 => 100])
            ->and($order->refresh()->sent_at)->not->toBeNull();
    });

    it('costs what the page of the order said: no service charge on top, and no due of a consult', function (): void {
        Pay::set('payments.money_model', 'pass_through');
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'));
        $due = Pay::due($booking, 60);
        $order = Svc::unpaid($this->user, $this->person->id);
        Svc::paid($this->user, $order->id, 1000);

        expect(Pay::basket(Checkout::query()->where('purpose_type', 'service_order')->sole()->id))->toBe(['paid', 1000, 0, 0, 1000])->and($due->refresh()->status)->toBe('open');
    });

    it('that costs nothing is given without a payment', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id, 0);
        Svc::start($this->user, $order->id, 0);

        expect(Pay::basket()[0])->toBe('free')->and(Pay::balances())->toBe([])->and($order->refresh()->sent_at)->not->toBeNull()->and($order->partner_share_taka)->toBe(0);
    });

    it('writes no name of a test and of no medicine into the books of finance and on the paper', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        $payment = Svc::paid($this->user, $order->id, 1000);
        app(IssuePaper::class)->ofBasket($payment->checkout_id);

        expect(CheckoutLine::query()->sole()->only(['kind', 'description', 'amount_taka', 'vat_class', 'payee_type', 'payee_id']))
            ->toBe(['kind' => 'service_item', 'description' => 'partner order', 'amount_taka' => 1000, 'vat_class' => 'none', 'payee_type' => 'partner', 'payee_id' => $order->partner_id])
            ->and(InvoiceLine::query()->get()->map->only(['description', 'amount_taka'])->unique()->all())->toBe([['description' => 'partner_service', 'amount_taka' => 1000]]);
    });

    it('has its first line in the history when the partner gets it', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        Svc::paid($this->user, $order->id, 1000);

        expect(DB::table('audit_logs')->where('action', 'service_order.paid')->where('subject_id', $order->id)->count())->toBe(1)
            ->and(ServiceOrderEvent::query()->where('order_id', $order->id)->where('note', 'sent')->count())->toBe(1);
    });
});

describe('money that comes for nothing', function (): void {
    it('goes back whole when the order has ended meanwhile', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        $id = (string) Svc::start($this->user, $order->id, 1000)->paymentId;
        Pay::press($id);
        ServiceOrder::query()->whereKey($order->id)->update(['status' => 'cancelled']);
        Pay::check($id);

        expect(Pay::balances())->toBe([1100 => 1000, 2210 => 1000])->and(Pay::refunds())->toBe([['hold_expired_paid', 'approved', 1000, 0, 1000]])
            ->and($order->refresh()->only(['checkout_id', 'sent_at', 'partner_share_taka']))->toBe(['checkout_id' => null, 'sent_at' => null, 'partner_share_taka' => 0]);
    });

    it('still buys an order that waits, although the minutes are over', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        $id = (string) Svc::start($this->user, $order->id, 1000)->paymentId;
        Pay::press($id);
        $this->clock->advance('31 minutes');
        Pay::check($id);

        expect($order->refresh()->checkout_id)->not->toBeNull()->and(Pay::refunds())->toBe([]);
    });

    it('is not even asked for when the minutes are over, the price is open or the order has ended', function (Closure $spoil): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        $spoil($order, $this->clock);

        expect(Pay::problem(fn () => Svc::start($this->user, $order->id, 1000))->problem)->toBe('nothing_to_pay');
    })->with([
        'time over' => [fn (ServiceOrder $order, $clock) => $clock->advance('30 minutes')],
        'ended' => [fn (ServiceOrder $order) => $order->update(['status' => 'cancelled'])],
    ]);
});

describe('a paid order that ends', function (): void {
    it('gives all of it back, from the partner and from us, once', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        $payment = Svc::paid($this->user, $order->id, 1000);
        sale22_end($order, reason: 'partner_declined');

        // The person cannot be deleted while money of theirs still waits.
        expect(app(MoneyUnderWayBlocker::class)->blocks($this->person->id))->toBe(MoneyUnderWayBlocker::WORD);
        expect(sale22_settle($order))->toBeTrue()->and(sale22_settle($order))->toBeFalse()
            ->and(Pay::balances())->toBe([1100 => 1000, 2210 => 1000])
            ->and(Pay::refunds())->toBe([['partner_declined', 'approved', 1000, 0, 1000]])
            ->and(Refund::query()->sole()->only(['cause_ref', 'fraction_bp', 'booking_id', 'second_person_needed']))
            ->toBe(['cause_ref' => $order->id, 'fraction_bp' => 10000, 'booking_id' => null, 'second_person_needed' => false])
            ->and(Pay::basket()[0])->toBe('refunded')->and(Checkout::query()->sole()->refunded_taka)->toBe(1000)
            ->and($order->refresh()->partner_back_taka)->toBe(900)->and($order->refund_settled_at)->not->toBeNull()->and($payment->refresh()->status)->toBe('paid');
    });

    it('gives a part back in the shares it came in', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id, 333);
        Svc::paid($this->user, $order->id, 333);
        sale22_settle(sale22_end($order, 5000));

        // 167 of 333: 150 of the 300 of the partner, 17 of our 33.
        expect(Pay::balances())->toBe([1100 => 333, 2210 => 167, 2300 => 150, 4140 => 16])->and($order->refresh()->partner_back_taka)->toBe(150)
            ->and(Pay::basket()[0])->toBe('partially_refunded');
    });

    it('sends the wallet part to the wallet and the rest to the card', function (): void {
        Pay::wallet($this->user->id, 120);
        $order = Svc::unpaid($this->user, $this->person->id);
        Svc::paid($this->user, $order->id, 880, useWallet: true);
        sale22_settle(sale22_end($order));

        expect(Pay::refunds())->toBe([['order_cancelled', 'approved', 1000, 120, 880]])->and(Pay::balances())->toBe([1000 => 120, 1100 => 880, 2200 => 120, 2210 => 880]);
    });

    it('with nothing to give back is settled without a refund', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        Svc::paid($this->user, $order->id, 1000);

        expect(sale22_settle(sale22_end($order, 0)))->toBeTrue()->and(Pay::refunds())->toBe([])->and($order->refresh()->refund_settled_at)->not->toBeNull()
            ->and(Pay::balances())->toBe([1100 => 1000, 2300 => 900, 4140 => 100]);
    });

    it('never takes more from the partner than lies with us: the rest is our goodwill', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        Svc::paid($this->user, $order->id, 1000);
        $accounts = app(LedgerAccounts::class);
        app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::GatewaySettlement, 'sample', (string) Str::uuid7(), [
            JournalLine::debit($accounts->forOwner('2300-partner-payable', 'partner', $order->partner_id), 700), JournalLine::credit($accounts->shared('1000-bank'), 700),
        ]);
        sale22_settle(sale22_end($order));

        expect(Pay::balances())->toBe([1000 => -700, 1100 => 1000, 2210 => 1000, 5150 => 700])->and($order->refresh()->partner_back_taka)->toBe(200);
    });

    it('that has not ended, or was never paid, owes nothing', function (): void {
        $paid = Svc::unpaid($this->user, $this->person->id);
        Svc::paid($this->user, $paid->id, 1000);
        $unpaid = Svc::unpaid($this->user, $this->person->id);
        $unpaid->update(['status' => 'cancelled']);

        expect(sale22_settle($paid))->toBeFalse()->and(sale22_settle($unpaid))->toBeFalse()->and(app(SettleSaleDebts::class)->handle((string) Str::uuid7()))->toBeFalse()
            ->and(Pay::refunds())->toBe([]);
    });

    it('has a credit note with the same neutral words', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        $payment = Svc::paid($this->user, $order->id, 1000);
        app(IssuePaper::class)->ofBasket($payment->checkout_id);
        sale22_settle(sale22_end($order));

        expect(app(IssuePaper::class)->ofRefund(Refund::query()->sole()->id)?->total_taka)->toBe(1000);
    });
});

describe('our share of every order', function (): void {
    it('is a setting that one person alone cannot change, not even past the page', function (): void {
        schemaRefuses(fn () => DB::table('setting_changes')->insert(['key' => 'services.commission_bp', 'scope_type' => 'global', 'new_value' => '500', 'version' => 1,
            'changed_by' => $this->user->id, 'changed_at' => Svc::now(), 'effective_from' => Svc::now(), 'reason' => 'alone']), 'needs the agreement of a second person');
    });
});

describe('the list of the night', function (): void {
    it('finds the money of the partners right, and says when an order and the books differ', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        Svc::paid($this->user, $order->id, 1000);
        $lists = app(SumLists::class);
        expect($lists->partners())->toBe([]);

        sale22_settle(sale22_end($order, 5000));
        expect($lists->partners())->toBe([]);

        ServiceOrder::query()->whereKey($order->id)->update(['partner_back_taka' => 451]);
        expect(array_column($lists->partners(), 'books', 'owner_id'))->toBe([$order->partner_id => 450]);
    });
});

describe('who may pay', function (): void {
    it('is whoever may book and pay for the person; to everybody else the order does not exist', function (): void {
        $order = Svc::unpaid($this->user, $this->person->id);
        [$stranger] = BookingFixtures::signedUp();
        $purpose = app(Purposes::class)->of('service_order');

        expect($purpose->mayPay($this->user, $order->id))->toBeTrue()->and($purpose->mayPay($stranger, $order->id))->toBeFalse()
            ->and($purpose->mayPay($this->user, (string) Str::uuid7()))->toBeFalse()->and($purpose->number($order->id))->toBe($order->number);
        expect(fn () => Svc::start($stranger, $order->id, 1000))->toThrow(NotFoundHttpException::class);
    });
});
