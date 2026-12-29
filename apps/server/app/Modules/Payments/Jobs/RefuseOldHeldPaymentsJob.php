<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Every five minutes: a risky payment that nobody decided for `payments.held_hours` goes back (plan-WP-13 decision 15). */
final class RefuseOldHeldPaymentsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    public function handle(DecideHeldPayment $decide, SettingsService $settings, Clock $clock): void
    {
        $before = $clock->now()->subHours($settings->int('payments.held_hours'));
        $after = null;
        do {
            $ids = Payment::query()->where('status', PaymentStatus::OnHold->value)->where('hold_reason', HoldReason::Risk->value)->where('validated_at', '<=', $before)
                ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))->orderBy('id')->limit(self::AT_ONCE)->pluck('id')->all();
            foreach ($ids as $id) {
                try {
                    $decide->refuseByClock($id);
                } catch (Throwable $e) {
                    // One payment that fails does not keep the money of the others.
                    report($e);
                }
                $after = $id;
            }
        } while (count($ids) === self::AT_ONCE);
    }
}
