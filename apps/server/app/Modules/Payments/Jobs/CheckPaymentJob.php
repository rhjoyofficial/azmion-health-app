<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\PaymentDiary;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\CheckPlan;
use App\Modules\Payments\Support\SilentBank;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Asks the bank about one payment and settles with its answer (plan-WP-13 decisions 8, 9 and 12). The question goes out before any row is
 * held. No answer changes nothing but the time of the next question. A paid payment is asked about too when somebody has a reason: a
 * second payment under its number is heard of in no other way.
 */
final class CheckPaymentJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const int APART_SECONDS = 10;

    public int $timeout = 55;

    /** A job that got lost holds back the next one no longer than this. */
    public int $uniqueFor = 120;

    public function __construct(public readonly string $paymentId)
    {
        $this->onQueue(QueueName::Payments->value);
    }

    /**
     * For a notice and for the waiting page, however often they come: the first question goes out now, the next one ten seconds later, and
     * one at most waits. The last word is never lost.
     */
    public static function soon(string $paymentId): void
    {
        $isFirst = Cache::add("payments:asked:{$paymentId}", true, self::APART_SECONDS);
        $question = self::dispatch($paymentId);
        if (! $isFirst) {
            $question->delay(self::APART_SECONDS);
        }
    }

    public function uniqueId(): string
    {
        return $this->paymentId;
    }

    public function handle(GatewayBinding $gateways, SettlePayment $settle, CheckPlan $plan, PaymentDiary $diary, SilentBank $silence): void
    {
        $payment = Payment::query()->find($this->paymentId);
        if ($payment === null) {
            return;
        }
        $plan->begin($payment->id);
        try {
            $valId = $diary->validationId($payment);
            $tries = $gateways->for($payment->gateway)->ask($payment->tran_id, $valId);
        } catch (GatewayFailed $e) {
            Log::warning('payments.no_answer', ['payment_id' => $payment->id, 'reason' => $e->why]);
            $plan->next($payment->id, hasAnswered: false);
            $silence->tell($payment);

            return;
        }
        $diary->answer($payment, $tries, $valId !== null);
        $settle->handle($payment->id, $tries);
        $plan->next($payment->id, hasAnswered: true);
    }
}
