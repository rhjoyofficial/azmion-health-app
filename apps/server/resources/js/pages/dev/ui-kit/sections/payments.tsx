// Gallery section of the patient's money (plan-WP-13, group B): what a sum is made of, the word for each payment, and a refund in every
// state it can have.
import { BasketBadge } from '@/kit/money/basket-badge';
import { PriceLines } from '@/kit/money/price-lines';
import { RefundTrack } from '@/kit/money/refund-track';
import { payPage, refundTrack } from '@/kit/money/test-fixtures';
import type { MyPaymentState, RefundStatus } from '@/types/payment-pages';

const states: MyPaymentState[] = [
    'under_way',
    'held',
    'unused',
    'not_paid',
    'paid',
    'free',
    'partially_refunded',
    'refunded',
];
const refunds: RefundStatus[] = [
    'requested',
    'approved',
    'initiated',
    'succeeded',
    'failed',
];

export default function PaymentsSection() {
    return (
        <div className="flex max-w-2xl flex-col gap-8">
            <PriceLines
                lines={payPage.withWallet!.lines}
                totalLabel="Total"
                totalTaka={payPage.withWallet!.to_pay_taka}
            />
            <div className="flex flex-wrap gap-2">
                {states.map((state) => (
                    <BasketBadge key={state} state={state} />
                ))}
            </div>
            {refunds.map((status) => (
                <RefundTrack
                    key={status}
                    refund={{
                        ...refundTrack,
                        status,
                        walletTaka: 100,
                        nettedTaka: 50,
                        doneAt:
                            status === 'succeeded'
                                ? '2027-01-20T06:00:00Z'
                                : null,
                    }}
                />
            ))}
        </div>
    );
}
