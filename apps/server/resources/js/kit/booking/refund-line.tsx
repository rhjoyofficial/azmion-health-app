// The money that goes back for a booking (plan-WP-12 decision 29, plan-WP-13 decisions 20 to 23): how much of what was paid, where it is
// now, why and since when. While nobody can say how much, it says that and no sum. "Given back" is said only when it has arrived.
import { DateText } from '@/kit/display/text';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { RefundLine as Refund } from '@/types/booking-pages';

/** The reasons of a booked time. Those of the line for an instant doctor get their words with WP-12b; until then no reason is shown. */
const reasons = [
    'patient_cancel',
    'doctor_unavailable',
    'office_cancel',
    'hold_expired_paid',
];

export function RefundLine({
    refund,
    feeTaka,
}: {
    refund: Refund;
    feeTaka: number;
}) {
    const { t, digits, grouping } = useI18n();
    const money = (value: number) => formatMoney(value, { digits, grouping });
    const { state, taka, walletTaka, nettedTaka, reason } = refund;
    const isAllWallet = walletTaka > 0 && walletTaka === taka;

    return (
        <div className="flex min-w-0 flex-col gap-1 text-body text-text-primary">
            <p className="text-body-strong">
                {taka === null
                    ? t('booking_mine.refund.not_yet')
                    : taka === 0
                      ? t('booking_mine.refund.none')
                      : taka >= feeTaka
                        ? t('booking_mine.refund.all', { taka: money(taka) })
                        : t('booking_mine.refund.part', {
                              taka: money(taka),
                              fee: money(feeTaka),
                          })}
            </p>
            {isAllWallet ? (
                <p>{t('booking_mine.refund.to.wallet')}</p>
            ) : state === 'on_its_way' || state === 'given_back' ? (
                <p>{t(`booking_mine.refund.${state}`)}</p>
            ) : null}
            {walletTaka > 0 && !isAllWallet ? (
                <p>
                    {t('booking_mine.refund.wallet_part', {
                        taka: money(walletTaka),
                    })}
                </p>
            ) : null}
            {nettedTaka > 0 ? (
                <p>
                    {t('booking_mine.refund.netted', {
                        taka: money(nettedTaka),
                    })}
                </p>
            ) : null}
            <p className="text-small text-text-secondary">
                {reason !== null && reasons.includes(reason)
                    ? `${t(`booking.refund.reason.${reason}`)}, `
                    : null}
                <DateText value={refund.decidedAt} mode="datetime" />
            </p>
        </div>
    );
}
