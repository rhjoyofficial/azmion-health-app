// The page with the sum (plan-WP-13 decisions 4 to 9). What is on the button is what is sent, a changed price is shown and never paid by
// itself, and every refusal has its words and one way on. What the browser itself does is in pay.browser.test.tsx.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { forgetPayments } from '@/kit/booking/pay-desk';
import {
    anotherVisit,
    lastVisit,
    lineDies,
    sentAway,
    serverAnswers,
    serverFails,
    serverRefuses,
    visit,
    visitEnds,
} from '@/kit/booking/visits';
import {
    BOOKING_AT,
    PAY_AT,
    dueAlone,
    payPage,
} from '@/kit/money/test-fixtures';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { currentTestPage, expectNoAxeViolations } from '@/kit/test/setup';
import type { PayPage } from '@/types/payment-pages';
import Pay from './pay';

const mine = (key: string, facts: Record<string, string> = {}) =>
    Object.entries(facts).reduce(
        (words, [name, value]) => words.replace(`{${name}}`, value),
        w('en', `payments.pay.${key}`),
    );
const step = (key: string) => w('en', `booking_steps.${key}`);
const button = (name: string) => screen.getByRole('button', { name });
const pay = (taka = '550৳') => button(mine('button', { taka }));
const posted = () =>
    visit.mock.calls.filter(([, options]) => options?.method === 'post');

/** The server refuses, and the page comes anew with it: `code` as PaymentProblem flashes it. */
function refuses(
    view: ReturnType<typeof renderKit>,
    code: string | null,
    words: string,
    now: Partial<PayPage> = {},
) {
    (currentTestPage() as { flash: object }).flash =
        code === null ? {} : { payment_problem: { code, facts: {} } };
    serverRefuses({ form: words });
    view.rerender(<Pay {...payPage} {...now} />);
}

beforeEach(() => {
    visit.mockReset();
    // oxlint-disable-next-line typescript/unbound-method
    vi.mocked(router.on).mockClear();
    signedIn({}, PAY_AT);
});
afterEach(() => {
    vi.useRealTimers();
    forgetPayments();
});

describe('the sum', () => {
    it('stands on the page with what it is made of, and on the button', async () => {
        renderKit(<Pay {...payPage} />);

        expect(
            [...document.querySelectorAll('dl > div')].map(
                (line) => line.textContent,
            ),
        ).toEqual([
            "Doctor's fee500৳",
            'Open amount from before50৳',
            'You pay now550৳',
        ]);
        expect(pay()).toBeEnabled();
        expect(screen.getByRole('timer')).toBeVisible();
        await expectNoAxeViolations();
    });

    it('is what the press sends, and nothing else', async () => {
        const user = userEvent.setup();

        renderKit(<Pay {...payPage} />);
        await user.click(pay());

        expect(lastVisit()).toMatchObject([
            PAY_AT,
            {
                method: 'post',
                data: { use_wallet: false, total: 550, instead: false },
            },
        ]);
    });

    it('changes with the wallet, which nobody switches on but the person', async () => {
        const user = userEvent.setup();

        renderKit(<Pay {...payPage} />);
        const wallet = screen.getByRole('switch', { name: mine('wallet') });
        expect(wallet).not.toBeChecked();
        expect(screen.getByText('200৳ is in it.')).toBeVisible();
        await user.click(wallet);
        expect(screen.getByText('-200৳')).toBeVisible();
        await user.click(pay('350৳'));

        expect(lastVisit()[1]).toMatchObject({
            data: { use_wallet: true, total: 350, instead: false },
        });
    });

    // VERIFY-13a M2: back from the bank, the page had forgotten the choice and asked for the full sum.
    it('stands with the wallet when the running payment has it, and keeps what the person then chooses', async () => {
        const user = userEvent.setup();
        const running = {
            ...payPage,
            running: 'this' as const,
            runningUrl: '/app/payments/t1/wait',
            usesWallet: true,
        };
        const view = renderKit(<Pay {...running} />);
        const wallet = screen.getByRole('switch', { name: mine('wallet') });

        expect(wallet).toBeChecked();
        expect(button(mine('go_on', { taka: '350৳' }))).toBeEnabled();
        await user.click(wallet);
        view.rerender(<Pay {...running} />);
        expect(wallet).not.toBeChecked();
        expect(button(mine('go_on', { taka: '550৳' }))).toBeEnabled();
        await user.click(wallet);
        await user.click(button(mine('go_on', { taka: '350৳' })));
        expect(lastVisit()[1]).toMatchObject({
            data: { use_wallet: true, total: 350 },
        });
    });

    it('is looked at first when the server switches the wallet', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Pay {...payPage} />);

        view.rerender(<Pay {...payPage} usesWallet />);
        expect(pay('350৳')).toBeDisabled();
        await waitFor(() => expect(pay('350৳')).toBeEnabled());
        await user.click(pay('350৳'));
        expect(posted()).toHaveLength(1);
    });

    it('is zero when the wallet pays all, and says so', async () => {
        const user = userEvent.setup();

        renderKit(
            <Pay
                {...payPage}
                walletTaka={900}
                withWallet={{
                    lines: [
                        { kind: 'doctor_service', taka: 500 },
                        { kind: 'wallet', taka: -500 },
                    ],
                    to_pay_taka: 0,
                }}
            />,
        );
        await user.click(screen.getByRole('switch'));
        expect(screen.getByText(mine('how_wallet'))).toBeVisible();
        await user.click(button(mine('button_wallet')));

        expect(lastVisit()[1]).toMatchObject({
            data: { use_wallet: true, total: 0 },
        });
    });

    it('has no switch without a wallet', () => {
        renderKit(<Pay {...payPage} walletTaka={0} withWallet={null} />);

        expect(screen.queryByRole('switch')).toBeNull();
    });
});

describe('a price that changed', () => {
    const newer: Partial<PayPage> = {
        withoutWallet: {
            lines: [{ kind: 'doctor_service', taka: 600 }],
            to_pay_taka: 600,
        },
    };

    it('is shown with its words, paid only by a new press, and not by one that comes at once', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const user = userEvent.setup({
            advanceTimers: (ms) => vi.advanceTimersByTime(ms),
        });
        const view = renderKit(<Pay {...payPage} />);

        await user.click(pay());
        refuses(view, 'price_changed', 'The amount has changed.', newer);

        expect(posted()).toHaveLength(1);
        expect(screen.getByRole('alert')).toHaveTextContent(
            'The amount has changed.',
        );
        expect(screen.getByText(mine('now', { taka: '600৳' }))).toBeVisible();
        expect(pay('600৳')).toBeDisabled();
        act(() => {
            vi.advanceTimersByTime(900);
        });
        expect(pay('600৳')).toBeEnabled();
        expect(posted()).toHaveLength(1);

        await user.click(pay('600৳'));
        expect(lastVisit()[1]).toMatchObject({ data: { total: 600 } });
    });
});

describe('a press', () => {
    it('is one payment, also pressed twice, and shuts the page meanwhile', async () => {
        const user = userEvent.setup();

        renderKit(<Pay {...payPage} />);
        await user.dblClick(pay());
        await user.keyboard('{Enter}');

        expect(posted()).toHaveLength(1);
        expect(screen.getByText(step('pay.paying'))).toBeVisible();
        expect(screen.getByRole('switch')).toBeDisabled();
        expect(document.body).not.toHaveTextContent(/nothing was paid/i);
        await expectNoAxeViolations();
    });

    it.each([
        ['the line dies', () => lineDies(), 'lost.payment'],
        ['the server fails', () => serverFails(), 'failed.payment'],
        ['another visit takes its place', () => visitEnds(), 'failed.payment'],
    ])(
        'leaves a doubt when %s, and "Look" asks the server',
        async (_how, ends, words) => {
            const user = userEvent.setup();

            renderKit(<Pay {...payPage} />);
            await user.click(pay());
            ends();

            // As a doubt: "It did not work" would invite a second payment.
            expect(screen.queryByRole('alert')).toBeNull();
            const doubt = screen
                .getByText(step('doubt.payment'))
                .closest<HTMLElement>('[role="status"]')!;
            expect(doubt).toHaveAttribute('data-tone', 'warning');
            expect(doubt).toHaveTextContent(step(words));
            // Nobody starts a second payment before the server has said what became of the first.
            expect(pay()).toBeDisabled();
            await user.click(
                within(doubt).getByRole('button', {
                    name: step('failed.look'),
                }),
            );
            expect(lastVisit()).toMatchObject([
                window.location.pathname,
                {
                    method: 'get',
                    only: expect.arrayContaining(['running', 'withoutWallet']),
                },
            ]);
            serverAnswers();
            expect(screen.getByText(step('failed.not_paid'))).toBeVisible();
            expect(pay()).toBeEnabled();
            expect(posted()).toHaveLength(1);
        },
    );

    it('does not say "not paid" when the server knows of a payment that runs', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Pay {...payPage} />);

        await user.click(pay());
        lineDies();
        await user.click(button(step('failed.look')));
        view.rerender(
            <Pay
                {...payPage}
                running="this"
                runningUrl="/app/payments/t1/wait"
            />,
        );
        serverAnswers();

        expect(document.body).not.toHaveTextContent(step('failed.not_paid'));
        expect(screen.getByText(mine('running.title'))).toBeVisible();
    });

    it('claims nothing when the page was too old to be read', async () => {
        const user = userEvent.setup();

        const view = renderKit(<Pay {...payPage} />);
        await user.click(pay());
        serverRefuses({ expired: '' });

        expect(screen.queryByRole('alert')).toBeNull();
        expect(pay()).toBeEnabled();

        // Nothing went out, so nothing is in doubt when the page is opened again.
        view.unmount();
        renderKit(<Pay {...payPage} />);
        expect(screen.queryByText(step('pay.left'))).toBeNull();
        expect(pay()).toBeEnabled();
    });

    it('is told to whoever wants to leave before its answer', async () => {
        const user = userEvent.setup();

        renderKit(<Pay {...payPage} />);
        await user.click(pay());
        anotherVisit('get', '/app');

        expect(
            screen.getByRole('alertdialog', { name: step('leave.title') }),
        ).toHaveTextContent(step('leave.payment'));
        expect(document.body).not.toHaveTextContent(/nothing was paid/i);
    });

    it('does not run out with the time: the answer comes to this page', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Pay {...payPage} />);
        const late = <Pay {...payPage} serverNow="2027-01-15T06:10:00.000Z" />;

        await user.click(pay());
        view.rerender(late);
        expect(screen.getByText(step('pay.paying'))).toBeVisible();
        expect(screen.queryByText(mine('over'))).toBeNull();

        // Nobody knows: "The time is over" would say that nothing was paid.
        lineDies();
        view.rerender(late);
        expect(screen.getByText(step('doubt.payment'))).toBeVisible();
        expect(screen.queryByText(mine('over'))).toBeNull();
        expect(pay()).toBeDisabled();
        expect(button(step('failed.look'))).toBeEnabled();
    });

    it('takes the answer to the press before it away', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Pay {...payPage} />);

        await user.click(pay());
        refuses(view, 'no_bank_page', 'The bank gave no page.');
        // The button was shut meanwhile, and the browser took the focus off it.
        expect(document.activeElement).toContainElement(
            screen.getByText('The bank gave no page.'),
        );

        await user.click(pay());
        expect(screen.queryByText('The bank gave no page.')).toBeNull();
        lineDies();
        expect(screen.getByText(step('doubt.payment'))).toBeVisible();
        expect(screen.queryByText('The bank gave no page.')).toBeNull();
    });
});

describe('the page of the bank', () => {
    const shown = () =>
        act(() => {
            window.dispatchEvent(
                Object.assign(new Event('pageshow'), { persisted: true }),
            );
        });
    const isOpening = () => {
        expect(screen.getByText(step('pay.opening'))).toBeVisible();
        // Shut as the busy button of the kit is: it keeps the focus.
        expect(screen.getByRole('button', { name: /550৳/ })).toHaveAttribute(
            'aria-disabled',
            'true',
        );
        expect(document.body).not.toHaveTextContent(step('failed.payment'));
        expect(document.body).not.toHaveTextContent(step('lost.payment'));
    };

    it('opens: said until it is there, with the button shut, also on a slow line', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const user = userEvent.setup({
            advanceTimers: (ms) => vi.advanceTimersByTime(ms),
        });

        renderKit(<Pay {...payPage} />);
        await user.click(pay());
        await sentAway();
        isOpening();
        expect(
            screen.queryByRole('button', { name: step('failed.look') }),
        ).toBeNull();

        act(() => {
            vi.advanceTimersByTime(60_000);
        });
        isOpening();
        expect(posted()).toHaveLength(1);

        // It does not come: the way on is to ask, not to pay again.
        await user.click(button(step('failed.look')));
        serverAnswers();
        expect(screen.getByText(step('failed.not_paid'))).toBeVisible();
        expect(pay()).toBeEnabled();
        await expectNoAxeViolations();
    });

    it('never came: the look says that the payment runs and leads on to it, however often its own answer gets lost', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const user = userEvent.setup({
            advanceTimers: (ms) => vi.advanceTimersByTime(ms),
        });
        const view = renderKit(<Pay {...payPage} />);
        const look = () => user.click(button(step('failed.look')));

        await user.click(pay());
        await sentAway();
        act(() => {
            vi.advanceTimersByTime(16_000);
        });
        for (const lost of [lineDies, serverFails, lineDies]) {
            await look();
            lost();
            isOpening();
            expect(screen.getByRole('timer')).toBeVisible();
        }
        expect(posted()).toHaveLength(1);

        await look();
        view.rerender(
            <Pay
                {...payPage}
                running="this"
                runningUrl="/app/payments/t1/wait"
            />,
        );
        serverAnswers();
        expect(screen.getByText(mine('running.title'))).toBeVisible();
        expect(screen.getByRole('timer')).toBeVisible();
        expect(document.body).not.toHaveTextContent(step('pay.opening'));

        // "Go on" asks the server for the page of the bank again; it gives the one of this payment (StartPaymentTest).
        await user.click(button(mine('go_on', { taka: '550৳' })));
        expect(lastVisit()).toMatchObject([
            PAY_AT,
            { method: 'post', data: { total: 550, instead: false } },
        ]);
        await sentAway();
        isOpening();
        expect(posted()).toHaveLength(2);
    });

    it('was left with "Back": the server is asked at once, and until it has answered nothing can be paid', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Pay {...payPage} />);

        await user.click(pay());
        await sentAway();
        shown();

        expect(lastVisit()).toMatchObject([
            window.location.pathname,
            { method: 'get', only: expect.arrayContaining(['running']) },
        ]);
        expect(document.body).not.toHaveTextContent(step('pay.opening'));
        expect(pay()).toBeDisabled();

        view.rerender(
            <Pay
                {...payPage}
                running="this"
                runningUrl="/app/payments/t1/wait"
            />,
        );
        serverAnswers();
        expect(screen.getByText(mine('running.title'))).toBeVisible();
        expect(document.body).not.toHaveTextContent(step('pay.left'));
        expect(document.body).not.toHaveTextContent(step('failed.not_paid'));
        expect(posted()).toHaveLength(1);
    });

    it('was left with "Back" and the line is dead: the doubt stays, and the button stays shut', async () => {
        const user = userEvent.setup();

        renderKit(<Pay {...payPage} />);
        await user.click(pay());
        await sentAway();
        shown();
        lineDies();

        expect(screen.getAllByText(step('pay.left'))).toHaveLength(2);
        expect(pay()).toBeDisabled();
        await user.click(button(step('failed.look')));
        serverAnswers();
        expect(screen.getByText(step('failed.not_paid'))).toBeVisible();
        expect(pay()).toBeEnabled();
    });

    it('says nothing of a payment when "Back" comes from elsewhere', () => {
        renderKit(<Pay {...payPage} />);
        shown();
        serverAnswers();

        expect(document.body).not.toHaveTextContent(step('failed.not_paid'));
        expect(pay()).toBeEnabled();
    });
});

describe('every refusal has its words and one way on', () => {
    async function refused(
        code: string | null,
        now: Partial<PayPage> = {},
    ): Promise<ReturnType<typeof userEvent.setup>> {
        const user = userEvent.setup();
        const view = renderKit(<Pay {...payPage} />);

        await user.click(pay());
        refuses(view, code, `Refused: ${code}.`, now);
        expect(screen.getByText(`Refused: ${code}.`)).toBeVisible();

        return user;
    }

    it.each([
        ['too_little_time'],
        ['below_minimum'],
        ['nothing_to_pay'],
        // The consent is due: Booking says it, without a code.
        [null],
    ])('%s: back to the booking', async (code) => {
        await refused(code);

        const news = screen.getByRole('alert').parentElement!;
        expect(within(news).getByRole('link')).toHaveAttribute(
            'href',
            BOOKING_AT,
        );
    });

    it('no_bank_page: the same button again', async () => {
        const user = await refused('no_bank_page');

        await user.click(pay());
        expect(posted()).toHaveLength(2);
    });

    it('attempt_replaced: what became of the other one', async () => {
        await refused('attempt_replaced', {
            running: 'this',
            runningUrl: '/app/payments/t2/wait',
        });

        expect(
            screen.getByRole('link', { name: mine('running.look') }),
        ).toHaveAttribute('href', '/app/payments/t2/wait');
    });

    it('payments_not_open: paused, and "look again"', async () => {
        const user = await refused('payments_not_open', { payUrl: null });

        expect(screen.getByText(mine('paused'))).toBeVisible();
        expect(screen.queryByRole('button', { name: /550৳/ })).toBeNull();
        await user.click(button(mine('look_again')));
        expect(lastVisit()[1]).toMatchObject({ method: 'get' });
    });

    it('due_in_other_payment: go there, or stop it after a question', async () => {
        const user = await refused('due_in_other_payment', {
            running: 'due',
            runningUrl: '/app/people/p1/bookings/b0/pay',
            stopUrl: '/app/payments/c0/stop',
        });

        expect(
            screen.getByRole('link', { name: mine('due.open') }),
        ).toHaveAttribute('href', '/app/people/p1/bookings/b0/pay');
        expect(screen.queryByRole('button', { name: /550৳/ })).toBeNull();
        await user.click(button(mine('due.stop')));
        expect(posted()).toHaveLength(1);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: mine('due.stop'),
            }),
        );
        expect(lastVisit()).toMatchObject([
            '/app/payments/c0/stop',
            { method: 'post' },
        ]);
        lineDies();
        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            step('doubt.try_again'),
        );
        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            step('lost.try_again'),
        );
    });

    it('due_in_other_payment, and this person may not see that one: says only that there is one', async () => {
        await refused('due_in_other_payment', { running: 'due' });

        expect(screen.getByText(mine('due.hidden'))).toBeVisible();
        expect(button(mine('look_again'))).toBeEnabled();
        expect(
            screen.queryByRole('button', { name: mine('due.stop') }),
        ).toBeNull();
        await expectNoAxeViolations();
    });

    it('being_paid_by_another: "pay instead", with a question of its own', async () => {
        const user = await refused('being_paid_by_another', {
            isPaidByAnother: true,
        });

        await user.click(button(mine('another.button', { taka: '550৳' })));
        expect(posted()).toHaveLength(1);
        const question = screen.getByRole('alertdialog', {
            name: mine('another.ask'),
        });
        await user.click(
            within(question).getByRole('button', {
                name: mine('another.wait'),
            }),
        );
        expect(posted()).toHaveLength(1);

        await user.click(button(mine('another.button', { taka: '550৳' })));
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: mine('button', { taka: '550৳' }),
            }),
        );
        expect(posted()).toHaveLength(2);
        expect(lastVisit()[1]).toMatchObject({
            data: { use_wallet: false, total: 550, instead: true },
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});

describe('what the page knows before a press', () => {
    it('a payment of this booking that runs: look first, and go on with it second', async () => {
        const user = userEvent.setup();

        renderKit(
            <Pay
                {...payPage}
                running="this"
                runningUrl="/app/payments/t1/wait"
            />,
        );
        expect(
            screen.getByRole('link', { name: mine('running.look') }),
        ).toHaveAttribute('href', '/app/payments/t1/wait');
        await user.click(button(mine('go_on', { taka: '550৳' })));
        expect(posted()).toHaveLength(1);
    });

    it('somebody else pays right now: never named, and one press on the page pays nothing', async () => {
        const user = userEvent.setup();

        renderKit(<Pay {...payPage} isPaidByAnother />);
        expect(screen.getByText(mine('another.title'))).toBeVisible();
        await user.dblClick(button(mine('another.button', { taka: '550৳' })));

        expect(posted()).toHaveLength(0);
        await expectNoAxeViolations();
    });

    // VERIFY-13a M1: the bank had taken the money once, and the page asked for it a second time.
    it.each([
        ['the time still runs', '2027-01-15T06:00:00.000Z'],
        ['the time is over', '2027-01-15T06:10:00.000Z'],
    ])(
        'money for it is looked at, %s: says so and until when, and asks for none',
        async (_name, serverNow) => {
            renderKit(
                <Pay
                    {...payPage}
                    serverNow={serverNow}
                    checkedUntil="2027-01-16T06:00:00Z"
                />,
            );

            expect(screen.getByText(step('checked.title'))).toBeVisible();
            expect(screen.getByText(/by 16\/01\/2027 12:00/)).toHaveTextContent(
                /Do not pay again/,
            );
            expect(screen.queryByRole('button', { name: /৳/ })).toBeNull();
            expect(screen.queryByRole('switch')).toBeNull();
            expect(screen.queryByRole('timer')).toBeNull();
            expect(screen.queryByText(mine('over'))).toBeNull();
            expect(
                screen.getAllByRole('link', { name: mine('to_booking') }),
            ).toHaveLength(1);
            await expectNoAxeViolations();
        },
    );

    it.each(['en', 'bn'] as const)(
        'an open amount alone is looked at: no word of a consult or of its time, %s',
        async (locale) => {
            renderKit(
                <Pay {...dueAlone} checkedUntil="2027-01-16T06:00:00Z" />,
                { locale },
            );

            expect(
                screen.getByText(w(locale, 'payments.pay.checked_due.title')),
            ).toBeVisible();
            expect(
                screen.queryByText(w(locale, 'booking_steps.checked.title')),
            ).toBeNull();
            expect(screen.queryByRole('button', { name: /৳/ })).toBeNull();
            expect(
                screen.getAllByRole('link', {
                    name: w(locale, 'payments.pay.to_wallet'),
                }),
            ).toHaveLength(1);
            await expectNoAxeViolations();
        },
    );

    it('a first payment did not count: says that it goes back and that this is a new one', async () => {
        renderKit(<Pay {...payPage} firstGoesBack />);

        expect(screen.getByText(mine('first.title'))).toBeVisible();
        expect(screen.getByText(mine('first.body'))).toHaveTextContent(
            /goes back by itself.*new payment/,
        );
        expect(pay()).toBeEnabled();
        await expectNoAxeViolations();
    });

    it('the time is over: no button, and the way back to the booking', () => {
        renderKit(<Pay {...payPage} serverNow="2027-01-15T06:10:00.000Z" />);

        expect(screen.queryByRole('button', { name: /550৳/ })).toBeNull();
        expect(screen.getByText(mine('over'))).toBeVisible();
        expect(
            screen.getByRole('link', { name: mine('to_booking') }),
        ).toHaveAttribute('href', BOOKING_AT);
    });

    it('practice is called practice', () => {
        renderKit(<Pay {...payPage} isPractice />);

        expect(screen.getByText(mine('practice'))).toBeVisible();
    });

    it('for whom it is paid', () => {
        renderKit(<Pay {...payPage} barName="Rahima Begum" />);

        expect(screen.getByText('Acting for Rahima Begum')).toBeVisible();
    });
});
