<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Foundation\Actions\RaiseFraudSignal;
use App\Modules\Foundation\Models\FraudSignal;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Refund;

/**
 * One payer who gets refund after refund by hand, or cancels late again and again, stands on the fraud list for a person to look at
 * (plan-WP-13 decision 45). Nothing is blocked by it, and one open line per payer is enough.
 *
 * A late cancel that gives nothing back has no refund and is not seen here.
 */
final class WatchRepeatedRefunds
{
    public const string SIGNAL = 'repeated_refunds';

    private const int DAYS = 30;

    private const int SCORE = 50;

    public function __construct(private readonly SettingsService $settings, private readonly RaiseFraudSignal $raise, private readonly Clock $clock) {}

    public function handle(RefundDecided $event): void
    {
        // The money is decided and stands: a list that fails is written down and spoils nothing.
        rescue(fn () => $this->look($event->refundId));
    }

    private function look(string $refundId): void
    {
        $refund = Refund::query()->findOrFail($refundId);
        if (! self::counts($refund)) {
            return;
        }
        $payerId = Checkout::query()->findOrFail($refund->checkout_id)->payer_user_id;
        $byReason = Refund::query()->join('checkouts', 'checkouts.id', '=', 'refunds.checkout_id')->where('checkouts.payer_user_id', $payerId)
            ->whereIn('refunds.status', RefundStatus::LIVE)->where('refunds.created_at', '>', $this->clock->now()->subDays(self::DAYS))
            ->where(static fn ($query) => $query->whereIn('refunds.reason_code', ['complaint', 'admin'])
                ->orWhere(static fn ($late) => $late->where('refunds.reason_code', 'patient_cancel')->where('refunds.fraction_bp', '<', 10000)))
            // One refund may have several rows: one per basket, and one per try.
            ->groupBy('refunds.reason_code')->selectRaw('refunds.reason_code AS why, count(DISTINCT refunds.cause_ref) AS times')->toBase()->pluck('times', 'why')
            ->map(static fn (mixed $times): int => (int) $times);
        if ($byReason->sum() < $this->settings->int('refunds.signal_count')
            || FraudSignal::query()->where('signal', self::SIGNAL)->where('subject_type', 'user')->where('subject_id', $payerId)->where('status', 'open')->exists()) {
            return;
        }
        $this->raise->handle(self::SIGNAL, 'user', $payerId, self::SCORE, ['days' => self::DAYS, 'late_cancels' => $byReason->get('patient_cancel', 0),
            'by_hand' => $byReason->get('complaint', 0) + $byReason->get('admin', 0)]);
    }

    private static function counts(Refund $refund): bool
    {
        return in_array($refund->reason_code, ['complaint', 'admin'], true) || ($refund->reason_code === 'patient_cancel' && $refund->fraction_bp < 10000);
    }
}
