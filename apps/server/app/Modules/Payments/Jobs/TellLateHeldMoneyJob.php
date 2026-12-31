<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Actions\Checkout\TellLateHeldMoney;
use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Every hour: money of another sum or currency that is held longer than `payments.held_hours` (plan-WP-13 decision 15). */
final class TellLateHeldMoneyJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    public function handle(TellLateHeldMoney $tell, SettingsService $settings, Clock $clock): void
    {
        $before = $clock->now()->subHours($settings->int('payments.held_hours'));
        $after = null;
        do {
            $ids = Payment::query()->where('status', PaymentStatus::OnHold->value)->where('hold_reason', '<>', HoldReason::Risk->value)->where('validated_at', '<=', $before)
                ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))->orderBy('id')->limit(self::AT_ONCE)->pluck('id')->all();
            foreach ($ids as $id) {
                try {
                    $tell->handle($id);
                } catch (Throwable $e) {
                    // One payment that fails does not keep the others from being seen.
                    report($e);
                }
                $after = $id;
            }
        } while (count($ids) === self::AT_ONCE);
    }
}
