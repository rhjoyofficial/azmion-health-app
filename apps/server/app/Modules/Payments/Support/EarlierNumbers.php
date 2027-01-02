<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Enums\EarlierSays;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Refund;

/**
 * A refund that is tried again has a number at the bank for every try (plan-WP-13 decisions 24 and 25). An earlier one may be paid after
 * all, long after two people read "not arrived" in the panel. All of them are asked, and only a no to every one lets the money go. Writes
 * nothing: AskBeforeItLeaves does. No row is held while the bank is asked.
 *
 * "We do not know" about a number is settled by one of two things: the bank had refused it at once, so it never had a number there to ask
 * with; or two people have looked for exactly this number in the panel and let the next try go (TellPanel).
 */
final readonly class EarlierNumbers
{
    public function __construct(private GatewayBinding $gateways) {}

    public function ask(Refund $refund): EarlierAnswer
    {
        $payment = $refund->payment;
        $tries = $this->tries($refund);
        if ($payment === null || $tries === []) {
            return new EarlierAnswer(EarlierSays::Nothing);
        }
        [$onItsWay, $unknown] = [[], []];
        foreach ($tries as $one) {
            $order = new RefundOrder((string) $one->gateway_refund_no, (string) $payment->gateway_bank_tran_id, $one->cash_taka, $one->gateway_refund_ref);
            try {
                $answer = $this->gateways->for($payment->gateway)->refundState($order);
            } catch (GatewayFailed $e) {
                if (! $e->isCancelledRefund()) {
                    $unknown[] = $one;
                }

                continue;
            }
            if ($answer->state === 'done') {
                return new EarlierAnswer(EarlierSays::Arrived, $answer->bankRef ?? $one->gateway_refund_ref ?? $one->gateway_refund_no);
            }
            if ($answer->state === 'processing') {
                $onItsWay[] = $one;
            }
        }
        if ($onItsWay !== []) {
            return new EarlierAnswer(EarlierSays::OnItsWay, numbers: self::numbers($onItsWay));
        }
        $unknown = $unknown === [] ? [] : $this->unsettled($refund, $tries, $unknown);

        return $unknown === [] ? new EarlierAnswer(EarlierSays::Nothing) : new EarlierAnswer(EarlierSays::Unknown, numbers: self::numbers($unknown));
    }

    /**
     * @param  list<Refund>  $tries
     * @param  list<Refund>  $unknown
     * @return list<Refund>
     */
    private function unsettled(Refund $refund, array $tries, array $unknown): array
    {
        $agreed = MoneyApproval::query()->where('kind', TellPanel::KIND)->where('status', 'approved')
            ->whereIn('subject_id', [$refund->id, ...array_column($tries, 'id')])->get(['subject_id', 'payload']);
        [$letGo, $endedByPeople] = [[], []];
        foreach ($agreed as $row) {
            isset($row->payload['earlier']) ? array_push($letGo, ...$row->payload['earlier']) : $endedByPeople[] = $row->subject_id;
        }

        return array_values(array_filter($unknown, static function (Refund $one) use ($letGo, $endedByPeople): bool {
            $refusedAtOnce = $one->status === RefundStatus::Failed->value && $one->gateway_refund_ref === null && ! in_array($one->id, $endedByPeople, true);

            return ! $refusedAtOnce && ! in_array($one->gateway_refund_no, $letGo, true);
        }));
    }

    /** @return list<Refund> every try of this money that has a number and is not the one on its way now, newest first */
    private function tries(Refund $refund): array
    {
        $isDecided = $refund->status === RefundStatus::Approved->value;
        if ($refund->retry_of_id === null) {
            return $isDecided && $refund->gateway_refund_no !== null ? [$refund] : [];
        }
        $rows = Refund::query()->where('checkout_id', $refund->checkout_id)->get()->keyBy('id');
        $sent = [];
        for ($one = $isDecided ? $refund : $rows->get($refund->retry_of_id); $one !== null; $one = $rows->get((string) $one->retry_of_id)) {
            if ($one->gateway_refund_no !== null) {
                $sent[] = $one;
            }
        }

        return $sent;
    }

    /**
     * @param  list<Refund>  $refunds
     * @return list<string>
     */
    private static function numbers(array $refunds): array
    {
        return array_map(static fn (Refund $one): string => (string) $one->gateway_refund_no, $refunds);
    }
}
