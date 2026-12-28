// One refund as the payer reads it: how much, why, and where it is now. "Given back" is said only when the bank has said that it
// arrived; that it took the request means "on its way" (plan-WP-13, refunds). While a second person still has to agree, no sum is promised.
import type { ReactNode } from 'react';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { RefundStatus, RefundTrack as Track } from '@/types/payment-pages';

const tones: Record<RefundStatus, BadgeTone> = {
    requested: 'neutral',
    approved: 'info',
    initiated: 'info',
    succeeded: 'success',
    failed: 'warning',
    rejected: 'neutral',
};

export function RefundTrack({
    refund,
    children,
}: {
    refund: Track;
    /** "Into my wallet instead", when the server offers it. */
    children?: ReactNode;
}) {
    const { t, digits, grouping } = useI18n();
    const money = (taka: number) => formatMoney(taka, { digits, grouping });
    const { status, backTaka, walletTaka, nettedTaka } = refund;
    const isAgreed = status !== 'requested' && status !== 'rejected';
    const isAllWallet = walletTaka > 0 && walletTaka === backTaka;

    return (
        <div className="flex min-w-0 flex-col items-start gap-1 text-body text-text-primary">
            <Badge tone={tones[status]}>{t(`payments.refund.${status}`)}</Badge>
            {isAgreed && backTaka > 0 ? (
                <p className="text-body-strong">
                    {t(
                        isAllWallet
                            ? 'payments.refund.to_wallet'
                            : 'payments.refund.back',
                        { taka: money(backTaka) },
                    )}
                </p>
            ) : null}
            {isAgreed && walletTaka > 0 && !isAllWallet ? (
                <p>
                    {t('payments.refund.wallet_part', {
                        taka: money(walletTaka),
                    })}
                </p>
            ) : null}
            {isAgreed && nettedTaka > 0 ? (
                <p>
                    {t('payments.refund.netted', { taka: money(nettedTaka) })}
                </p>
            ) : null}
            {isAllWallet || status === 'succeeded' ? null : (
                <p>{t(`payments.refund.${status}_body`)}</p>
            )}
            <p className="text-small text-text-secondary">
                {t(`payments.reason.${refund.reason}`)}
                {', '}
                <DateText value={refund.decidedAt} mode="datetime" />
            </p>
            {refund.doneAt === null ? null : (
                <p className="text-small text-text-secondary">
                    {t('payments.refund.done_at')}{' '}
                    <DateText value={refund.doneAt} mode="datetime" />
                </p>
            )}
            {children}
        </div>
    );
}
