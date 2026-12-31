<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Checkout;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\Discount;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\DiscountWish;
use App\Modules\Payments\Contracts\PurposeFacts;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\BasketDiscounts;
use App\Modules\Payments\Support\CheckoutOffer;
use App\Modules\Payments\Support\DueLine;
use App\Modules\Payments\Support\GatewayDoor;
use App\Modules\Payments\Support\MoneyBeingChecked;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PriceLines;
use App\Modules\Payments\Support\Purposes;
use App\Modules\Payments\Support\Quote;
use App\Modules\Payments\Support\WalletBalance;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The sums a patient sees before they pay (plan-WP-13 decision 4). It reads only and holds nothing: StartPayment works everything out again
 * under its locks and refuses another sum. Both follow the same rules, so the sum shown here is the sum it takes (PayPageTest).
 */
final class QuoteCheckout
{
    public function __construct(
        private readonly GatewayDoor $door,
        private readonly Purposes $purposes,
        private readonly PriceLines $prices,
        private readonly Discounts $discounts,
        private readonly BasketDiscounts $cuts,
        private readonly WalletBalance $wallet,
        private readonly MoneyBeingChecked $checked,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  DiscountWish|null  $wish  null: what the payment that runs now was started with, else no code and no tokens
     *
     * @throws NotFoundHttpException no such thing, or this login may not pay for it
     * @throws PaymentProblem as Discounts::quote(), about the code
     */
    public function handle(User $payer, string $purposeType, string $purposeId, ?DiscountWish $wish = null): CheckoutOffer
    {
        $purpose = $this->purposes->of($purposeType);
        if (! $purpose->mayPay($payer, $purposeId)) {
            throw new NotFoundHttpException;
        }
        $facts = $purpose->facts($purposeId);
        $gateway = $this->door->gateway();

        $living = Checkout::query()->where('purpose_type', $purposeType)->where('purpose_id', $purposeId)->whereIn('status', CheckoutStatus::LIVING)->first();
        $own = $living?->payer_user_id === $payer->id ? $living : null;
        $attempt = $living === null ? null : $this->attemptOf($living);
        $dues = PatientDue::openWith($facts)->orderBy('id')->get();
        $holder = $this->holderOf($dues->pluck('in_checkout_id')->filter()->all(), $own);

        $model = $own->money_model ?? $this->settings->enum('payments.money_model');
        $lines = array_values($dues->map(DueLine::of(...))->all());
        $walletTaka = $this->wallet->free($payer->id) + ($own !== null && $attempt !== null ? $own->wallet_used_taka : 0);
        $running = $own !== null && $attempt !== null ? CheckoutOffer::THIS : ($holder !== null ? CheckoutOffer::DUE : null);
        $runs = $running === CheckoutOffer::THIS ? $own : ($holder !== null && $this->purposes->of($holder->purpose_type)->mayPay($payer, $holder->purpose_id) ? $holder : null);

        $wish ??= $own !== null && $attempt !== null ? $this->discounts->wishOf($own->id) : new DiscountWish;
        $discount = $this->cuts->quote($payer->id, $purposeType, $facts, $model, $wish, $own?->id);

        return new CheckoutOffer(
            facts: $facts,
            isOpen: $gateway !== null,
            isPractice: $gateway?->name() === GatewayBinding::PRACTICE,
            walletTaka: $walletTaka,
            withWallet: $this->withWallet($facts, $model, $lines, $walletTaka, $gateway?->minimumTaka() ?? GatewayBinding::MINIMUM_TAKA, $discount),
            // A sum below the smallest one of the bank is shown as it is; the press then says what the smallest one is.
            withoutWallet: $this->withoutWallet($facts, $model, $lines, $gateway?->minimumTaka() ?? GatewayBinding::MINIMUM_TAKA, $discount),
            isPaidByAnother: $living !== null && $own === null && $attempt !== null,
            running: $running,
            runs: $runs,
            attemptId: $running === CheckoutOffer::THIS ? $attempt->id : null,
            usesWallet: $running === CheckoutOffer::THIS && $own->wallet_used_taka > 0,
            checkedUntil: $this->checked->untilOf($purposeType, [$purposeId])[$purposeId] ?? null,
            firstGoesBack: $this->checked->firstGoesBack($purposeType, $purposeId),
            discount: $discount,
        );
    }

    /** @param list<DueLine> $dues */
    private function withWallet(PurposeFacts $facts, string $model, array $dues, int $walletTaka, int $minimumTaka, Discount $discount): ?Quote
    {
        if ($walletTaka <= 0) {
            return null;
        }
        try {
            $quote = $this->prices->quote($facts, $model, $dues, $walletTaka, $minimumTaka, $discount);
        } catch (PaymentProblem) {
            return null;
        }

        return $quote->walletTaka > 0 ? $quote : null;
    }

    /** @param list<DueLine> $dues */
    private function withoutWallet(PurposeFacts $facts, string $model, array $dues, int $minimumTaka, Discount $discount): Quote
    {
        try {
            return $this->prices->quote($facts, $model, $dues, 0, $minimumTaka, $discount);
        } catch (PaymentProblem) {
            return $this->prices->quote($facts, $model, $dues, 0, 0, $discount);
        }
    }

    private function attemptOf(Checkout $basket): ?Payment
    {
        return Payment::query()->where('checkout_id', $basket->id)->whereIn('status', PaymentStatus::ATTEMPT)->first();
    }

    /**
     * Another basket that holds an open due and still runs. One that is over lets go of it at the press (LetGoOfBasket::endIfOver).
     *
     * @param  array<array-key, mixed>  $basketIds
     */
    private function holderOf(array $basketIds, ?Checkout $own): ?Checkout
    {
        return Checkout::query()->whereKey(array_values(array_unique(array_diff($basketIds, [$own?->id]))))->whereIn('status', CheckoutStatus::LIVING)->orderBy('id')->get()
            ->first(fn (Checkout $one): bool => $one->expires_at->greaterThan($this->clock->now())
                && $this->purposes->of($one->purpose_type)->facts($one->purpose_id)->wanted);
    }
}
