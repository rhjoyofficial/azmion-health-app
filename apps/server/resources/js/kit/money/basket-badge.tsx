// What became of the money of one payment, in one word. The word says it; the colour only helps.
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import type { MyPaymentState } from '@/types/payment-pages';

const tones: Record<MyPaymentState, BadgeTone> = {
    under_way: 'info',
    held: 'warning',
    unused: 'warning',
    not_paid: 'neutral',
    paid: 'success',
    free: 'success',
    partially_refunded: 'info',
    refunded: 'info',
};

export function BasketBadge({ state }: { state: MyPaymentState }) {
    const { t } = useI18n();

    return <Badge tone={tones[state]}>{t(`payments.basket.${state}`)}</Badge>;
}
