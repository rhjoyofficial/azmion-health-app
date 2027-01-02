<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Papers;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\PaperKind;
use App\Modules\Payments\Jobs\RenderPaperJob;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\InvoiceLine;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\PaperNumbers;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes the receipt of a bought basket (and the invoice, for what the setting names) and the credit note of a refund (plan-WP-13
 * decision 34). Asked twice it gives the same paper: the person's row is held first, and only then it looks whether the paper is there.
 * The file is made later (RenderPaperJob). Money that bought nothing gets no paper, neither when it came nor when it goes back.
 */
final class IssuePaper
{
    /** The word of each kind of line, `papers.line.*`. A new kind has none until somebody decides how a paper names it. */
    private const array WORDS = ['doctor_service' => 'consult', 'platform_fee' => 'service_charge', 'due' => 'due', 'fee_difference' => 'fee_difference',
        'service_item' => 'partner_service'];

    /** What we paid of it. One line for all of them: a paper names no code and no step, for others see it too. */
    private const array DISCOUNTS = ['perk_discount', 'loyalty_discount', 'coupon_discount', 'token_discount'];

    private const string DISCOUNT = 'discount';

    /** A way to pay, not a thing that was bought. */
    private const string WALLET = 'wallet';

    private const array BOUGHT = [CheckoutStatus::Paid->value, CheckoutStatus::PartiallyRefunded->value, CheckoutStatus::Refunded->value];

    private const int ATTEMPTS = 3;

    public function __construct(
        private readonly PersonGuard $people,
        private readonly PaperNumbers $numbers,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @return list<Invoice> the receipt, and the invoice when there is one; none: nobody paid */
    public function ofBasket(string $checkoutId): array
    {
        return DB::transaction(function () use ($checkoutId): array {
            $this->people->hold(Checkout::query()->findOrFail($checkoutId, ['id', 'person_id'])->person_id);

            return $this->receipts(Checkout::query()->findOrFail($checkoutId));
        }, self::ATTEMPTS);
    }

    /** The credit note of this money, or null: it was not decided yet, was refused, or had bought nothing. */
    public function ofRefund(string $refundId): ?Invoice
    {
        return DB::transaction(function () use ($refundId): ?Invoice {
            $first = self::firstTry(Refund::query()->findOrFail($refundId));
            $basket = Checkout::query()->findOrFail($first->checkout_id);
            $this->people->hold($basket->person_id);
            $first = Refund::query()->findOrFail($first->id);
            if ($first->debt_entry_id === null || self::boughtNothing($first)) {
                return null;
            }
            $receipt = $this->receipts(Checkout::query()->findOrFail($basket->id))[0] ?? null;
            if ($receipt === null) {
                return null;
            }

            return Invoice::query()->where('refund_id', $first->id)->where('kind', PaperKind::CreditNote->value)->first()
                ?? $this->write(PaperKind::CreditNote, $basket, $first->amount_taka, [['back', $first->amount_taka, self::vatOf($basket)]], $first->payment_id, $first->id);
        }, self::ATTEMPTS);
    }

    /** @return list<Invoice> */
    private function receipts(Checkout $basket): array
    {
        if ($basket->money_paid_taka === 0 || ! in_array($basket->status, self::BOUGHT, true)) {
            return [];
        }
        $kinds = in_array($basket->purpose_type, $this->settings->list('documents.invoice_purposes'), true) ? [PaperKind::Receipt, PaperKind::Invoice] : [PaperKind::Receipt];
        $there = Invoice::query()->where('checkout_id', $basket->id)->whereIn('kind', [PaperKind::Receipt->value, PaperKind::Invoice->value])->get()->keyBy('kind');
        if ($there->has(PaperKind::Receipt->value)) {
            // What the setting says today changes nothing for a basket that has its papers.
            return array_values(array_filter([$there->get(PaperKind::Receipt->value), $there->get(PaperKind::Invoice->value)]));
        }
        $paymentId = self::paymentOf($basket);
        $lines = self::linesOf($basket);

        return array_map(fn (PaperKind $kind): Invoice => $this->write($kind, $basket, $basket->money_paid_taka, $lines, $paymentId), $kinds);
    }

    /** @param  list<array{0: string, 1: int, 2: string}>  $lines  word, taka, VAT class */
    private function write(PaperKind $kind, Checkout $basket, int $total, array $lines, ?string $paymentId, ?string $refundId = null): Invoice
    {
        $sum = array_sum(array_column($lines, 1));
        if ($sum !== $total) {
            throw new LogicException("the lines of a paper of basket {$basket->id} add up to {$sum} taka, not to {$total}");
        }
        $now = $this->clock->now();
        $paper = Invoice::query()->create(['number' => $this->numbers->next($kind, $now), 'kind' => $kind->value, 'checkout_id' => $basket->id,
            'payment_id' => $paymentId, 'refund_id' => $refundId, 'person_id' => $basket->person_id, 'total_taka' => $total, 'issued_at' => $now, 'updated_at' => $now]);
        foreach ($lines as $sort => [$word, $taka, $vat]) {
            InvoiceLine::query()->create(['invoice_id' => $paper->id, 'description' => $word, 'amount_taka' => $taka, 'vat_class' => $vat, 'sort' => $sort + 1]);
        }
        $this->audit->audit('paper.issued', $paper, after: ['kind' => $paper->kind, 'total_taka' => $total]);
        RenderPaperJob::dispatch($paper->id)->afterCommit();

        return $paper;
    }

    /** @return list<array{0: string, 1: int, 2: string}> */
    private static function linesOf(Checkout $basket): array
    {
        [$discounts, $bought] = CheckoutLine::query()->where('checkout_id', $basket->id)->where('kind', '<>', self::WALLET)->orderBy('id')->get()
            ->partition(static fn (CheckoutLine $line): bool => in_array($line->kind, self::DISCOUNTS, true));
        $lines = array_values($bought->map(static fn (CheckoutLine $line): array => [self::WORDS[$line->kind] ?? throw new LogicException("no words for a line of the kind {$line->kind}"),
            $line->amount_taka, $line->vat_class])->all());

        return $discounts->isEmpty() ? $lines : [...$lines, [self::DISCOUNT, (int) $discounts->sum('amount_taka'), 'none']];
    }

    /** The payment that bought the basket; null when the wallet paid it all. */
    private static function paymentOf(Checkout $basket): ?string
    {
        if ($basket->total_taka === 0) {
            return null;
        }

        return Payment::query()->where('checkout_id', $basket->id)->whereNotNull('paid_at')->where('late_after_hold', false)->sole(['id'])->id;
    }

    /** One line stands for the money back: it has the class of what was bought, when that was one class. */
    private static function vatOf(Checkout $basket): string
    {
        $classes = array_unique(array_column(array_filter(self::linesOf($basket), static fn (array $line): bool => $line[0] !== self::DISCOUNT), 2));

        return count($classes) === 1 ? reset($classes) : 'none';
    }

    /** The same money may be tried again or take another way: the paper belongs to the row it began with. */
    private static function firstTry(Refund $refund): Refund
    {
        while ($refund->retry_of_id !== null) {
            $refund = Refund::query()->findOrFail($refund->retry_of_id);
        }

        return $refund;
    }

    private static function boughtNothing(Refund $refund): bool
    {
        return $refund->payment_id !== null && Payment::query()->whereKey($refund->payment_id)->where('late_after_hold', true)->exists();
    }
}
