// One payment: the refunds as their own rows say, the receipts, and asking for money back.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import {
    lastVisit,
    lineDies,
    serverAnswers,
    serverRefuses,
    visit,
} from '@/kit/booking/visits';
import {
    PAYMENT_AT,
    paymentPage,
    paymentRow,
    refundTrack,
} from '@/kit/money/test-fixtures';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import MyPayment from './show';

const word = (key: string) => w('en', `payments.${key}`);
const ask = () => screen.getByRole('button', { name: word('ask.button') });

beforeEach(() => {
    visit.mockReset();
    signedIn({}, PAYMENT_AT);
});

describe('MyPayment', () => {
    it('shows the lines, the sum, the refund of its row, and the ways on', async () => {
        renderKit(
            <MyPayment
                {...paymentPage}
                payment={{
                    ...paymentRow,
                    state: 'partially_refunded',
                    backTaka: 250,
                }}
                refunds={[refundTrack]}
            />,
        );

        expect(screen.getByText('550৳')).toBeVisible();
        expect(screen.getByText('250৳ back')).toBeVisible();
        expect(screen.getByText(word('refund.initiated_body'))).toBeVisible();
        expect(
            screen.getByRole('link', { name: word('open_booking') }),
        ).toHaveAttribute('href', paymentPage.bookingUrl);
        await expectNoAxeViolations();
    });

    it('leads to no booking that this login may not see any more', () => {
        renderKit(<MyPayment {...paymentPage} bookingUrl={null} />);
        expect(
            screen.queryByRole('link', { name: word('open_booking') }),
        ).toBeNull();
    });

    it('has the receipts as links, and says when one is being made', () => {
        const view = renderKit(
            <MyPayment
                {...paymentPage}
                papers={[
                    {
                        kind: 'receipt',
                        number: 'R-2027-000001',
                        url: '/file/1',
                    },
                ]}
            />,
        );
        expect(
            screen.getByRole('link', { name: 'Receipt R-2027-000001' }),
        ).toHaveAttribute('href', '/file/1');
        expect(document.body).not.toHaveTextContent(word('paper.being_made'));

        view.rerender(<MyPayment {...paymentPage} isPaperBeingMade />);
        expect(screen.getByText(word('paper.being_made'))).toBeVisible();
        view.rerender(<MyPayment {...paymentPage} />);
        expect(document.body).not.toHaveTextContent(word('show.papers'));
    });

    it('asks for money back with a reason, once, and says that it was asked', async () => {
        const user = userEvent.setup();
        const view = renderKit(<MyPayment {...paymentPage} />);

        await user.click(ask());
        const dialog = screen.getByRole('alertdialog');
        const send = within(dialog).getByRole('button', {
            name: word('ask.send'),
        });
        expect(dialog).toHaveTextContent(word('ask.hint'));
        await user.type(within(dialog).getByRole('textbox'), 'The call broke');
        await user.dblClick(send);
        expect(visit).toHaveBeenCalledTimes(1);
        expect(lastVisit()).toMatchObject([
            `${PAYMENT_AT}/refund-request`,
            { method: 'post', data: { reason: 'The call broke' } },
        ]);
        serverAnswers();
        view.rerender(
            <MyPayment {...paymentPage} askRefundUrl={null} isRefundAsked />,
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByText(word('ask.asked'))).toBeVisible();
        expect(
            screen.queryByRole('button', { name: word('ask.button') }),
        ).toBeNull();
    });

    it.each([
        [
            'a refusal',
            () => serverRefuses({ form: 'Nothing is left.' }),
            'Nothing is left.',
        ],
        [
            'a dead line',
            () => lineDies(),
            w('en', 'booking_steps.doubt.try_again'),
        ],
    ])('keeps the reason after %s', async (_what, ends, says) => {
        const user = userEvent.setup();

        renderKit(<MyPayment {...paymentPage} />);
        await user.click(ask());
        await user.type(screen.getByRole('textbox'), 'The call broke');
        await user.click(
            screen.getByRole('button', { name: word('ask.send') }),
        );
        ends();

        expect(screen.getByRole('alertdialog')).toHaveTextContent(says);
        expect(screen.getByRole('textbox')).toHaveValue('The call broke');
    });

    it('shows the answer of the office, and lets ask again', () => {
        renderKit(
            <MyPayment
                {...paymentPage}
                refundAnswer="The consult took place."
            />,
        );
        expect(screen.getByText('The consult took place.')).toBeVisible();
        expect(ask()).toBeEnabled();
    });

    describe('"into my wallet instead"', () => {
        const ADDRESS = '/app/refunds/r1/to-wallet';
        const offered = {
            ...refundTrack,
            status: 'approved' as const,
            walletTaka: 100,
            leavesAt: '2027-01-15T07:10:00Z',
            toWalletUrl: ADDRESS,
        };
        const button = (key: string) =>
            screen.getByRole('button', { name: word(key) });
        const none = (key: string) =>
            screen.queryByRole('button', { name: word(key) });
        const page = (refund: typeof refundTrack) => (
            <MyPayment {...paymentPage} refunds={[refund]} />
        );

        it('is there only when the server offers it, with the time it is sent', () => {
            const view = renderKit(
                page({ ...refundTrack, status: 'approved' }),
            );
            expect(none('refund.into_wallet')).toBeNull();
            expect(
                screen.queryByText(word('refund.leaves_at'), { exact: false }),
            ).toBeNull();

            view.rerender(page(offered));
            expect(button('refund.into_wallet')).toBeEnabled();
            expect(
                screen.getByText(word('refund.leaves_at'), { exact: false }),
            ).toBeVisible();
        });

        it('asks once, names the part that would go to the card, and only then sends', async () => {
            const user = userEvent.setup();
            renderKit(page(offered));

            await user.click(button('refund.into_wallet'));
            expect(visit).not.toHaveBeenCalled();
            // 250 come back, and 100 of it is in the wallet already.
            expect(screen.getByRole('alertdialog')).toHaveTextContent('150৳');
            await user.click(
                screen.getByRole('button', {
                    name: w('en', 'common.actions.cancel'),
                }),
            );
            expect(visit).not.toHaveBeenCalled();

            await user.click(button('refund.into_wallet'));
            await user.click(button('refund.into_wallet_yes'));
            expect(visit).toHaveBeenCalledTimes(1);
            expect(lastVisit()).toMatchObject([ADDRESS, { method: 'post' }]);
        });

        it('left for the bank meanwhile: the button goes, and the words of the server stay', async () => {
            const user = userEvent.setup();
            const view = renderKit(page(offered));
            await user.click(button('refund.into_wallet'));
            await user.click(button('refund.into_wallet_yes'));

            serverRefuses({ form: 'This refund is on its way already.' });
            view.rerender(page(refundTrack));
            expect(screen.queryByRole('alertdialog')).toBeNull();
            expect(none('refund.into_wallet')).toBeNull();
            expect(
                screen.getByText('This refund is on its way already.'),
            ).toBeVisible();
            expect(
                screen.getByText(word('refund.initiated_body')),
            ).toBeVisible();
        });

        it('a line that died: it says so in the window, and may be pressed again', async () => {
            const user = userEvent.setup();
            renderKit(page(offered));
            await user.click(button('refund.into_wallet'));
            await user.click(button('refund.into_wallet_yes'));

            lineDies();
            expect(button('refund.into_wallet_yes')).toBeEnabled();
            await user.click(button('refund.into_wallet_yes'));
            expect(visit).toHaveBeenCalledTimes(2);
        });
    });
});
