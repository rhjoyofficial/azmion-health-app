<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Contracts\PaymentStep;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Support\Actions\DangerSignsNow;
use Throwable;

/**
 * May a new payment start (plan-WP-13 decision 2)? Three yeses: a payment company is bound, the office has not switched payments off
 * (`payments.enabled`), and a list of danger signs was published (kept from WP-12). One no is enough. Checks, refunds and the night do
 * not ask here: they go on.
 */
final class GatewayDoor implements PaymentDoor
{
    public function __construct(
        private readonly GatewayBinding $gateways,
        private readonly SettingsService $settings,
        private readonly DangerSignsNow $signs,
        private readonly Purposes $purposes,
    ) {}

    public function isOpen(): bool
    {
        return $this->gateway() !== null;
    }

    /** The company that takes a new payment now, or null: the door is shut. */
    public function gateway(): ?PaymentGateway
    {
        // Fail closed: a setting that cannot be read (not seeded yet) counts as no.
        try {
            return $this->settings->bool('payments.enabled') && $this->signs->everPublished() ? $this->gateways->current() : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function next(string $bookingId): PaymentStep
    {
        $personId = $this->purposes->of('booking')->facts($bookingId)->personId;

        return PaymentStep::redirect(PayAddress::pay($personId, $bookingId));
    }
}
