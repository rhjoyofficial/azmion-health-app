// Pieces that both pages of the orders show.
import { DateText } from '@/kit/display/text';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import type { OrderFacts } from '@/types/service-pages';

/** How the order stands. An order that waits for its payment says so: the partner knows nothing of it yet. */
export function OrderBadge({ order }: { order: OrderFacts }) {
    const { t } = useI18n();
    const word = order.payBy !== null ? 'unpaid' : order.status;
    const tone =
        order.status === 'completed'
            ? 'success'
            : order.payBy !== null
              ? 'warning'
              : order.status === 'cancelled' || order.status === 'rejected'
                ? 'neutral'
                : 'info';

    return <Badge tone={tone}>{t(`services.status.${word}`)}</Badge>;
}

/** The part of the day in which somebody comes. */
export function VisitText({ from, to }: { from: string; to: string | null }) {
    return (
        <span>
            <DateText value={from} />,{' '}
            <span className="whitespace-nowrap">
                <DateText value={from} mode="time" />
                {to === null ? null : (
                    <>
                        {' - '}
                        <DateText value={to} mode="time" />
                    </>
                )}
            </span>
        </span>
    );
}
