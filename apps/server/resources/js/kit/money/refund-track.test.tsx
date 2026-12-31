// What a refund says in each state. "Given back" only when the bank has said that it arrived; no sum before a second person agreed.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { RefundStatus, RefundTrack as Track } from '@/types/payment-pages';
import { RefundTrack } from './refund-track';
import { refundTrack } from './test-fixtures';

const word = (key: string) => w('en', `payments.${key}`);
const show = (refund: Partial<Track>) =>
    renderKit(<RefundTrack refund={{ ...refundTrack, ...refund }} />);

describe('RefundTrack', () => {
    it('says "on its way" while the bank has only taken the request', () => {
        show({ status: 'initiated' });
        expect(screen.getByText(word('refund.initiated'))).toBeVisible();
        expect(document.body).toHaveTextContent('5 to 7 working days');
        expect(document.body).not.toHaveTextContent(word('refund.succeeded'));
    });

    it('says "given back" with the time once it has arrived', () => {
        show({ status: 'succeeded', doneAt: '2027-01-20T06:00:00Z' });
        expect(screen.getByText(word('refund.succeeded'))).toBeVisible();
        expect(document.body).toHaveTextContent(word('refund.done_at'));
        expect(document.body).not.toHaveTextContent('working days');
    });

    it.each<RefundStatus>(['requested', 'rejected'])(
        'promises no sum while it is %s',
        (status) => {
            show({ status });
            expect(document.body).not.toHaveTextContent('৳');
            expect(
                screen.getByText(word(`refund.${status}_body`)),
            ).toBeVisible();
        },
    );

    it.each<RefundStatus>(['approved', 'initiated', 'failed'])(
        'names the sum while it is %s',
        (status) => {
            show({ status });
            expect(screen.getByText('250৳ back')).toBeVisible();
        },
    );

    it('says what goes into the wallet, all or a part, and what paid an old open amount', () => {
        const view = show({ status: 'succeeded', walletTaka: 250 });
        expect(screen.getByText('250৳ into your wallet')).toBeVisible();
        view.unmount();

        show({ walletTaka: 100, nettedTaka: 50 });
        expect(screen.getByText('250৳ back')).toBeVisible();
        expect(document.body).toHaveTextContent(
            '100৳ of it goes into your wallet.',
        );
        expect(document.body).toHaveTextContent('50৳ paid an open amount');
    });

    it('has a word for every reason of the server', () => {
        for (const reason of [
            'doctor_no_show',
            'patient_cancel',
            'reschedule_rule',
            'call_not_enough',
            'fee_difference',
            'instant_queue_timeout',
            'hold_expired_paid',
            'consent_refused',
            'unable_to_complete',
            'complaint',
            'admin',
            'doctor_unavailable',
            'queue_left',
            'office_cancel',
            'patient_no_show',
            'call_not_started',
            'paid_twice',
            'held_refused',
            'basket_changed',
            'partner_declined',
            'partner_silent',
            'order_cancelled',
            'prescription_stopped',
        ]) {
            const view = show({ reason });
            expect(document.body).toHaveTextContent(word(`reason.${reason}`));
            view.unmount();
        }
    });
});
