<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Checkout;

use App\Models\User;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The payer looks how their payment stands (plan-WP-13 decision 10). A look settles nothing: it may only ask that the bank is asked soon.
 * Money can still come for a payment that failed or ended here, so those are asked about too; one that has its money is not.
 */
final class WatchPayment
{
    private const int SECONDS = 10;

    /** @throws NotFoundHttpException no such payment, or somebody else's */
    public function handle(User $viewer, string $paymentId): Payment
    {
        $payment = Str::isUuid($paymentId) ? Payment::query()->with('checkout')->find($paymentId) : null;
        if ($payment === null || $payment->checkout->payer_user_id !== $viewer->id) {
            throw new NotFoundHttpException;
        }
        if (! in_array($payment->status, PaymentStatus::HAS_MONEY, true)) {
            self::askSoon($payment->id);
        }

        return $payment;
    }

    /** At most one question in 10 seconds for one payment, however many windows are open. */
    private static function askSoon(string $paymentId): void
    {
        if (Cache::add("payments.asked.{$paymentId}", true, self::SECONDS)) {
            CheckPaymentJob::dispatch($paymentId);
        }
    }
}
