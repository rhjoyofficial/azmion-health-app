// What is owed back for a booking (plan-WP-12 decision 29): how much of what was paid, why, since when it is decided, and where it
// goes. The words fit the patient and the office alike. It never says that money was sent: that is WP-13.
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
    const money = (taka: number) => formatMoney(taka, { digits, grouping });

    return (
        <div className="flex min-w-0 flex-col gap-1 text-body text-text-primary">
            <p className="text-body-strong">
                {refund.taka === 0
                    ? t('booking_mine.refund.none')
                    : refund.taka >= feeTaka
                      ? t('booking_mine.refund.all', {
                            taka: money(refund.taka),
                        })
                      : t('booking_mine.refund.part', {
                            taka: money(refund.taka),
                            fee: money(feeTaka),
                        })}
            </p>
            {refund.taka > 0 ? (
                // Nothing chosen = the way it was paid (plan-WP-12, the column refund_to).
                <p>
                    {t(
                        `booking_mine.refund.to.${refund.to ?? 'original_method'}`,
                    )}
                </p>
            ) : null}
            <p className="text-small text-text-secondary">
                {reasons.includes(refund.reason)
                    ? `${t(`booking.refund.reason.${refund.reason}`)}, `
                    : null}
                <DateText value={refund.decidedAt} mode="datetime" />
            </p>
        </div>
    );
}
