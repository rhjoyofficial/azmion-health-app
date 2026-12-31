<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\PurposeAnswer;
use App\Modules\Payments\Contracts\PurposeFacts;
use App\Modules\Payments\Contracts\SaleFacts;
use App\Modules\Prescriptions\Support\PharmacyPapers;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An order at a partner as the checkout sees it (plan-WP-22 decisions 19 to 22). The price is the one fixed on the order. A good payment
 * sends a lab order to the lab, and is the patient's yes to the price a pharmacy named; our share is fixed in that moment.
 */
final class OrderPurpose implements CheckoutPurpose
{
    public const string TYPE = 'service_order';

    public function __construct(
        private readonly OrderAccess $access,
        private readonly OrderMoves $moves,
        private readonly PersonAccess $people,
        private readonly PersonGuard $guard,
        private readonly StillSignedIn $signedIn,
        private readonly SettingsService $settings,
        private readonly OrderNotices $notices,
        private readonly PharmacyPapers $papers,
        private readonly Clock $clock,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    /** The scopes `bookings` and `payments`, and for medicine `prescriptions`, or 404. */
    public function assertPayable(User $payer, string $purposeId): void
    {
        $this->people->forget();
        $this->access->openAsPayer($payer, $purposeId);
    }

    public function mayPay(User $payer, string $purposeId): bool
    {
        try {
            $this->assertPayable($payer, $purposeId);

            return true;
        } catch (NotFoundHttpException) {
            return false;
        }
    }

    public function number(string $purposeId): ?string
    {
        $number = ServiceOrder::query()->whereKey($purposeId)->value('number');

        return is_string($number) ? $number : null;
    }

    /** Person, login, order. */
    public function lock(string $purposeId, ?User $payer = null): void
    {
        $this->guard->hold(ServiceOrder::query()->findOrFail($purposeId, ['id', 'person_id'])->person_id);
        if ($payer !== null) {
            $this->signedIn->assert($payer->id);
        }
        $this->moves->hold($purposeId);
    }

    public function facts(string $purposeId): PurposeFacts
    {
        $order = ServiceOrder::query()->findOrFail($purposeId);
        $isWanted = $this->isOpen($order) && $order->pay_by !== null && $order->pay_by->greaterThan($this->clock->now());

        return PurposeFacts::ofSale($order->person_id, $isWanted, $order->pay_by, $order->total_taka, $this->sale($order));
    }

    /** Money that comes a little late still buys an order that nobody ended meanwhile: no place was given away. */
    public function confirm(string $purposeId, string $checkoutId, ?User $payer = null): PurposeAnswer
    {
        $order = $this->moves->hold($purposeId) ?? throw new LogicException("basket {$checkoutId} is for an order that is gone");
        if ($order->checkout_id !== null) {
            return PurposeAnswer::Already;
        }
        if (! $this->isOpen($order)) {
            return PurposeAnswer::TooLate;
        }
        $sale = $this->sale($order);
        $bought = ['checkout_id' => $checkoutId, 'commission_bp' => $sale->commissionBp, 'partner_share_taka' => $sale->partnerTaka($order->total_taka)];
        if ($order->kind === OrderAccess::MEDICINE) {
            $this->moves->change($order, 'paid', [...$bought, 'status' => 'accepted'], 'paid', $payer?->id);
            $this->notices->partner($order, OrderNotices::PAID);
        } else {
            $this->moves->change($order, 'paid', [...$bought, 'sent_at' => $this->clock->now()], 'sent', $payer?->id);
            $this->notices->partner($order, OrderNotices::CAME_IN);
        }

        return PurposeAnswer::Given;
    }

    /** Medicines are only bought on a prescription that still counts (decision 5). */
    private function isOpen(ServiceOrder $order): bool
    {
        return $order->status === 'requested' && $order->checkout_id === null && $order->priced_at !== null
            && ($order->prescription_version_id === null || $this->papers->isValid($order->prescription_version_id));
    }

    /** Fixed with the payment; before that what was agreed with this partner, else what holds for all. */
    private function sale(ServiceOrder $order): SaleFacts
    {
        $agreed = Partner::query()->whereKey($order->partner_id)->value('commission_bp');

        return new SaleFacts($order->partner_id, $order->commission_bp ?? (is_int($agreed) ? $agreed : $this->settings->int('services.commission_bp')));
    }
}
