<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Finance;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Support\PatientDisplayNames;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Http\Support\FinanceRows;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\WaitingRows;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\HandRefundDesk;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaperLinks;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\SeesPayers;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Payments\Support\WalletBalance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** One payment on the page of finance, with everything that can be done about it. The buttons are asked again when they are pressed. */
final readonly class ShowPayment
{
    public function __construct(
        private FinanceRows $rows,
        private WaitingRows $waiting,
        private HandRefundDesk $desk,
        private TwoPeople $people,
        private SettingsService $settings,
        private PatientDisplayNames $names,
        private PaperLinks $papers,
        private WalletBalance $wallet,
        private SeesPayers $seesPayers,
    ) {}

    /**
     * @return array<string, mixed> FinancePaymentPage
     *
     * @throws NotFoundHttpException
     */
    public function handle(User $viewer, string $paymentId): array
    {
        $payment = Payment::query()->with('checkout')->findOr($paymentId, static fn () => throw new NotFoundHttpException);
        $basket = $payment->checkout ?? throw new NotFoundHttpException;
        $isOwn = $this->people->isOwn($viewer, $basket->payer_user_id, $basket->person_id);
        $seesPayer = $this->seesPayers->of($viewer);
        $mayGive = Gate::forUser($viewer)->allows(MoneyRights::HAND_REFUND);
        $request = $mayGive ? RefundRequest::query()->with('checkout')->where('checkout_id', $basket->id)->where('status', 'open')->first() : null;

        return [
            'payment' => FinanceRows::payment($payment),
            'bankNumber' => $payment->gateway_bank_tran_id,
            ...($seesPayer ? ['payerName' => $this->names->namesFor([$basket->payer_user_id])[$basket->payer_user_id] ?? null] : []),
            'lines' => array_values(CheckoutLine::query()->where('checkout_id', $basket->id)->orderBy('id')->get()
                ->map(static fn (CheckoutLine $line): array => ['kind' => $line->kind, 'taka' => $line->amount_taka])->all()),
            'refunds' => $this->rows->refunds($viewer, Refund::query()->where('checkout_id', $basket->id)->orderBy('id')->get()),
            'papers' => $this->papers->forFinance($basket->id),
            'waiting' => $this->waiting->ofPayment($viewer, $payment),
            'request' => $this->rows->openRequest($viewer, $request),
            'held' => $payment->status === PaymentStatus::OnHold->value ? $this->held($viewer, $payment, $isOwn) : null,
            'handRefund' => $mayGive && ! $isOwn ? $this->handRefund($basket) : null,
            'wallet' => ! $seesPayer ? null : ['freeTaka' => $this->wallet->free($basket->payer_user_id), 'aloneUpToTaka' => $this->people->threshold(),
                'adjustUrl' => ! $isOwn && Gate::forUser($viewer)->allows(MoneyRights::OF_KIND[AdjustWallet::KIND]) ? MoneyAddress::adjustWallet($basket->payer_user_id) : null],
            'listUrl' => MoneyAddress::PAYMENTS,
        ];
    }

    /** @return array<string, mixed> HeldPayment */
    private function held(User $viewer, Payment $payment, bool $isOwn): array
    {
        $isRisk = $payment->hold_reason === HoldReason::Risk->value;
        $whyNot = match (true) {
            ! Gate::forUser($viewer)->allows(MoneyRights::OF_KIND[DecideHeldPayment::KIND]) => 'no_right',
            $isOwn => 'own_side',
            default => null,
        };

        return [
            'confirmedPaisa' => $payment->hold_reason === HoldReason::Currency->value ? null : $payment->confirmed_paisa,
            'goesBackAt' => $isRisk ? $payment->validated_at?->addHours($this->settings->int('payments.held_hours'))->toIso8601ZuluString() : null,
            'releaseUrl' => $whyNot === null && $isRisk ? MoneyAddress::held($payment->id, 'release') : null,
            'refuseUrl' => $whyNot === null ? MoneyAddress::held($payment->id, 'refuse') : null,
            'releaseNeedsSecond' => $payment->amount_taka > $this->people->threshold(),
            'refuseNeedsSecond' => DecideHeldPayment::leavesARest($payment),
            'whyNot' => $whyNot,
        ];
    }

    /**
     * What can still go back, read the way RefundByHand reads it, under its locks: two ways to count would be two sums.
     *
     * @return array<string, mixed>|null HandRefundForm
     */
    private function handRefund(Checkout $basket): ?array
    {
        // A difference that was paid belongs to the price of the booking, and goes back from the page of its first payment.
        if ($basket->purpose_type !== 'booking' || ! in_array($basket->status, CheckoutStatus::BOUGHT, true)) {
            return null;
        }
        try {
            [$debt, $money] = DB::transaction(fn (): array => $this->desk->lock($basket->purpose_id), 3);
        } catch (PaymentProblem) {
            return null; // A due of it is being paid right now.
        }
        $left = HandRefundDesk::leftTaka($money);

        return $left === 0 ? null : ['url' => MoneyAddress::REFUNDS, 'checkoutId' => $basket->id, 'leftTaka' => $left, 'dueTaka' => $money->owedTaka(),
            'canBeShared' => $debt->isOver, 'aloneUpToTaka' => $this->people->threshold()];
    }
}
