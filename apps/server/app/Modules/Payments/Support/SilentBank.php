<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Notify\Models\Notification;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;

/** The bank gives no clear answer for longer than `payments.unknown_after_minutes`: the payer hears once that we are checking (plan-WP-13 decisions 12 and 49). */
final class SilentBank
{
    public function __construct(private readonly MoneyNotices $notices, private readonly SettingsService $settings, private readonly Clock $clock) {}

    public function tell(Payment $payment): void
    {
        if ($payment->created_at->addMinutes($this->settings->int('payments.unknown_after_minutes'))->greaterThan($this->clock->now())) {
            return;
        }
        $basket = Checkout::query()->findOrFail($payment->checkout_id, ['id', 'payer_user_id', 'status', 'created_at']);
        $isTold = in_array($basket->status, CheckoutStatus::BOUGHT, true) || Notification::query()->where('user_id', $basket->payer_user_id)
            ->where('created_at', '>=', $basket->created_at)->where('template_key', MoneyNotices::CHECKING)->where('data->id', $basket->id)->exists();
        if (! $isTold) {
            $this->notices->payer($basket->id, MoneyNotices::CHECKING, $payment->id);
        }
    }
}
