// The question before a cancel or before leaving the line of "a doctor now": what comes back and where it goes (plan-WP-12 decision 29).
// The numbers are those of the server, and the share that is shown goes back with the answer.
import { useState } from 'react';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { RadioGroup } from '@/kit/forms/radio-group';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { CancelOffer, RefundTo } from '@/types/booking-pages';

/**
 * What comes back, said before the button. An unpaid booking owes nothing, and whether it is still unpaid only the server knows: it
 * compares the share that was shown.
 */
export function CancelWords({
    offer,
    feeTaka,
}: {
    offer: CancelOffer;
    feeTaka: number;
}) {
    const { t, digits, grouping } = useI18n();
    const money = (taka: number) => formatMoney(taka, { digits, grouping });

    if (offer.shareTaka === null) {
        return t('booking_mine.cancel.unpaid');
    }
    if (feeTaka === 0) {
        return t('booking_mine.cancel.no_fee');
    }
    // An open amount of before is taken off first, so the sum alone would not add up with the fee.
    const due =
        offer.dueTaka > 0
            ? ` ${t('booking_mine.cancel.due', { taka: money(offer.dueTaka) })}`
            : '';
    if (offer.shareTaka === 0) {
        return t('booking_mine.cancel.none') + due;
    }

    return (
        (offer.shareTaka >= feeTaka
            ? t('booking_mine.cancel.all', { taka: money(offer.shareTaka) })
            : t('booking_mine.cancel.part', {
                  taka: money(offer.shareTaka),
                  fee: money(feeTaka),
              })) + due
    );
}

export function CancelDialog({
    offer,
    feeTaka,
    open,
    onOpenChange,
    busy,
    onConfirm,
    words,
}: {
    offer: CancelOffer;
    feeTaka: number;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    busy: boolean;
    onConfirm: (refundTo: RefundTo | null) => void;
    /** For what is no booked time: leaving the line of "a doctor now". */
    words?: { ask: string; final: string; confirm: string; keep: string };
}) {
    const { t } = useI18n();
    const [refundTo, setRefundTo] = useState<RefundTo>('original_method');

    return (
        <ConfirmDialog
            tone="danger"
            open={open}
            onOpenChange={onOpenChange}
            title={words?.ask ?? t('booking_mine.cancel.ask')}
            description={
                <>
                    <CancelWords offer={offer} feeTaka={feeTaka} />{' '}
                    {words?.final ?? t('booking_mine.cancel.final')}
                </>
            }
            confirmLabel={words?.confirm ?? t('booking_mine.cancel.confirm')}
            cancelLabel={words?.keep ?? t('booking_mine.cancel.keep')}
            busy={busy}
            onConfirm={() => onConfirm(offer.asksRefundTo ? refundTo : null)}
        >
            {offer.asksRefundTo ? (
                <RadioGroup
                    label={t('booking_mine.cancel.refund_to')}
                    options={(['original_method', 'wallet'] as const).map(
                        (way) => ({
                            value: way,
                            label: t(`booking_mine.cancel.to.${way}`),
                        }),
                    )}
                    value={refundTo}
                    onChange={setRefundTo}
                    disabled={busy}
                />
            ) : null}
        </ConfirmDialog>
    );
}
