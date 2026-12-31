<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\BankPage;
use App\Modules\Payments\Contracts\BankRefund;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Support\PayAddress;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;

/**
 * A bank of our own for a developer's computer and for tests (plan-WP-13 decision 2). It has its own memory in the cache, apart from our
 * tables, so it can say something else than we believe, as a real one does. No money moves and nothing leaves the house. Who may use it
 * is asked in GatewayBinding.
 */
final class PracticeGateway implements PaymentGateway
{
    /** How long it remembers a payment: a consult is booked weeks ahead, and its refund may come long after. */
    private const int DAYS = 200;

    public function __construct(private readonly Repository $memory, private readonly Clock $clock) {}

    public function name(): string
    {
        return GatewayBinding::PRACTICE;
    }

    public function minimumTaka(): int
    {
        return GatewayBinding::MINIMUM_TAKA;
    }

    public function clearingAccount(): string
    {
        return GatewayBinding::CLEARING;
    }

    public function open(PaymentOrder $order): BankPage
    {
        $this->write($order->tranId, ['paisa' => $order->amountTaka * 100, 'tries' => [], 'silent' => false, 'back' => []]);

        return new BankPage(Str::random(40), PayAddress::practiceBank($order->paymentId));
    }

    /**
     * Somebody presses a button on the page of the bank.
     *
     * @param  CarbonImmutable|null  $keptUntil  "late" is known only from a minute after this moment on
     */
    public function press(string $tranId, PracticeButton $button, ?CarbonImmutable $keptUntil = null): void
    {
        $page = $this->read($tranId) ?? throw new GatewayFailed('unknown number');
        $now = $this->clock->now();
        $try = [
            'state' => $button === PracticeButton::Failed ? BankState::Failed->value : BankState::Valid->value,
            'paisa' => $button === PracticeButton::WrongAmount ? $page['paisa'] - 100 : $page['paisa'],
            'risky' => $button === PracticeButton::Risky,
            'known_at' => ($button === PracticeButton::Late && $keptUntil !== null ? $keptUntil->addMinute() : $now)->toIso8601String(),
            'at' => $now->toIso8601String(),
        ];
        foreach (range(1, $button === PracticeButton::Twice ? 2 : 1) as $ignored) {
            $page['tries'][] = [...$try, 'number' => 'PRACTICE'.Str::upper(Str::random(16))];
        }
        $this->write($tranId, [...$page, 'silent' => $button === PracticeButton::SaysNothing]);
    }

    public function ask(string $tranId, ?string $valId = null): array
    {
        $page = $this->read($tranId);
        if ($page === null) {
            return [];
        }
        if ($page['silent']) {
            throw new GatewayFailed('no answer');
        }
        $known = array_filter($page['tries'], fn (array $try): bool => $this->clock->now()->greaterThanOrEqualTo(CarbonImmutable::parse($try['known_at'])));

        return $known === [] ? [new BankTry(BankState::Unattempted)] : array_values(array_map(static fn (array $try): BankTry => new BankTry(
            BankState::from($try['state']), $try['number'], $try['number'], $try['paisa'], 'BDT', $try['risky'], 'Practice', null, CarbonImmutable::parse($try['at']),
        ), $known));
    }

    /** What the bank does with every refund of this money from now on, and with those whose end nobody was told yet. */
    public function playRefunds(string $bankTranId, PracticeRefund $how): void
    {
        $page = $this->pageOf($bankTranId) ?? throw new GatewayFailed('unknown number');
        $page['refunds'] = $how->value;
        foreach ($page['back'] as $number => $back) {
            $page['back'][$number]['how'] = $back['told'] ? $back['how'] : $how->value;
        }
        $this->write($page['tran_id'], $page);
    }

    public function refund(RefundOrder $order): BankRefund
    {
        $page = $this->pageOf($order->bankTranId) ?? throw new GatewayFailed('unknown number');
        $how = PracticeRefund::from($page['refunds'] ?? PracticeRefund::Refunded->value);
        if ($how === PracticeRefund::Lost) {
            throw new GatewayFailed('no answer');
        }
        // One number, one refund: asked twice with the same number it says what it did.
        if (! isset($page['back'][$order->refundNo])) {
            if ($how === PracticeRefund::Refused || $this->leftPaisa($page, $order->bankTranId) < $order->amountTaka * 100) {
                return new BankRefund('refused');
            }
            $page['back'][$order->refundNo] = ['number' => $order->bankTranId, 'paisa' => $order->amountTaka * 100, 'how' => $how->value, 'told' => false];
            $this->write($page['tran_id'], $page);
        }
        if ($how === PracticeRefund::NoAnswer) {
            throw new GatewayFailed('no answer');
        }

        return new BankRefund('processing', self::reference($order->refundNo));
    }

    public function refundState(RefundOrder $order): BankRefund
    {
        $page = $this->pageOf($order->bankTranId) ?? throw new GatewayFailed('unknown number');
        $back = $page['back'][$order->refundNo] ?? null;
        if ($back === null) {
            return new BankRefund('refused');
        }
        $how = PracticeRefund::from($back['how']);
        if (in_array($how, [PracticeRefund::Refunded, PracticeRefund::Cancelled], true) && ! $back['told']) {
            $page['back'][$order->refundNo]['told'] = true;
            $this->write($page['tran_id'], $page);
        }

        return match ($how) {
            PracticeRefund::Refunded => new BankRefund('done', self::reference($order->refundNo)),
            PracticeRefund::OnItsWay => new BankRefund('processing', self::reference($order->refundNo)),
            PracticeRefund::Cancelled => throw new GatewayFailed(GatewayFailed::REFUND_CANCELLED),
            default => throw new GatewayFailed('no answer'),
        };
    }

    /** How many times this bank was asked to give this money back, under numbers of their own: more than one is money given twice. */
    public function refundsTaken(string $bankTranId): int
    {
        return count($this->pageOf($bankTranId)['back'] ?? []);
    }

    /** @param array<string, mixed> $page */
    private function leftPaisa(array $page, string $bankTranId): int
    {
        $paid = array_sum(array_map(fn (array $try): int => $try['number'] === $bankTranId ? $try['paisa'] : 0, $page['tries']));
        // What was cancelled did not go out.
        $gone = array_sum(array_map(fn (array $back): int => $back['number'] === $bankTranId && $back['how'] !== PracticeRefund::Cancelled->value ? $back['paisa'] : 0, $page['back']));

        return $paid - $gone;
    }

    private static function reference(string $refundNo): string
    {
        return 'PRACTICE-'.$refundNo;
    }

    /** @return array<string, mixed>|null */
    private function pageOf(string $bankTranId): ?array
    {
        $tranId = $this->memory->get("practice-bank:number:{$bankTranId}");

        return is_string($tranId) ? $this->read($tranId) : null;
    }

    /** @return array<string, mixed>|null */
    private function read(string $tranId): ?array
    {
        $page = $this->memory->get("practice-bank:page:{$tranId}");

        return is_array($page) ? $page : null;
    }

    /** @param array<string, mixed> $page */
    private function write(string $tranId, array $page): void
    {
        $until = $this->clock->now()->addDays(self::DAYS);
        $this->memory->put("practice-bank:page:{$tranId}", [...$page, 'tran_id' => $tranId], $until);
        foreach ($page['tries'] as $try) {
            $this->memory->put("practice-bank:number:{$try['number']}", $tranId, $until);
        }
    }
}
