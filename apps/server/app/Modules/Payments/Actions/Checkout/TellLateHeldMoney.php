<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Checkout;

use App\Core\Notify\NotificationLink;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\Differences;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\MoneyRights;
use Illuminate\Support\Facades\DB;

/**
 * Held money of another sum or currency has no clock that sends it back (plan-WP-13 decision 15), so it must not be forgotten: after
 * `payments.held_hours` its difference stands open, also when somebody closed it, and finance is told once for every time it was opened.
 */
final readonly class TellLateHeldMoney
{
    public function __construct(private Differences $differences, private MoneyNotices $notices, private SettingsService $settings, private Clock $clock) {}

    public function handle(string $paymentId): void
    {
        DB::transaction(function () use ($paymentId): void {
            $payment = Payment::query()->lockForUpdate()->find($paymentId);
            $isLate = $payment?->validated_at?->addHours($this->settings->int('payments.held_hours'))->lessThanOrEqualTo($this->clock->now()) === true;
            if ($payment === null || ! $isLate || $payment->status !== PaymentStatus::OnHold->value || $payment->hold_reason === HoldReason::Risk->value) {
                return;
            }
            $this->differences->see(DifferenceKind::Amount, ['payment_id' => $payment->id], $payment->amount_taka * 100, $payment->confirmed_paisa ?? 0, evenIfSolved: true);
            $event = MoneyDifference::query()->where('payment_id', $payment->id)->where('kind', DifferenceKind::Amount->value)->where('status', 'open')->sole()->id;
            DB::afterCommit(fn () => $this->notices->finance(MoneyRights::OF_KIND[DecideHeldPayment::KIND], MoneyNotices::FOR_FINANCE_HELD, new NotificationLink('payment', $payment->id), $event));
        }, 3);
    }
}
