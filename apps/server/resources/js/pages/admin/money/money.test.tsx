// The finance pages (plan-WP-13 decisions 15, 24 to 27 and 44): what stands there, what a press sends,
// that two presses are one, and that a refusal is said where the person pressed.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import MoneyHome from './index';
import FinancePayment from './payment';
import FinancePayments from './payments';
import FinanceRefunds from './refunds';
import {
    asked,
    heldPayment,
    home,
    listOf,
    ofMyOwn,
    onePayment,
    payments,
    refunds,
    request,
    triesOver,
    twice,
    wrongAmount,
} from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
const NOTE = 'The line broke down twice.';
const RIGHTS = ['payments.ledger.read', 'payments.refunds.issue'];

type Options = {
    onSuccess?: (page: unknown) => void;
    onFinish?: () => void;
    onHttpException?: (response: { status: number }) => unknown;
};
const sent = () => {
    const [url, data, options] = post.mock.lastCall ?? [];

    return { url, data, options: options as unknown as Options };
};
const press = (
    name: string | RegExp,
    inside: Pick<typeof screen, 'getByRole'> = screen,
) => userEvent.click(inside.getByRole('button', { name }));
const dialog = () => within(screen.getByRole('alertdialog'));
const write = (text: string) =>
    userEvent.type(dialog().getByRole('textbox'), text);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/money', { permissions: RIGHTS });
});

const pages: Record<string, ReactElement> = {
    'the first page': <MoneyHome {...home} />,
    'the payments': <FinancePayments {...payments} />,
    'one payment': <FinancePayment {...onePayment} request={request} />,
    'a held payment': <FinancePayment {...heldPayment} />,
    'the refunds': <FinanceRefunds {...refunds} request={request} />,
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'finance, %s',
    (_name, { locale, theme }) => {
        it.each(Object.keys(pages))('%s is axe clean', async (name) => {
            applyTheme(theme);
            const { container } = renderKit(pages[name], { locale });
            await expectNoAxeViolations(container);
        });
    },
);

describe('what waits for a second person', () => {
    it('is agreed to with one request, also after two presses', async () => {
        renderKit(<MoneyHome {...home} />);
        await press('Agree: Give money back, 3,000৳');
        expect(dialog().getByText('3,000৳')).toBeInTheDocument();
        await press('Agree', dialog());
        await press('Agree', dialog());

        expect(post).toHaveBeenCalledTimes(1);
        expect(sent()).toMatchObject({ url: asked.approveUrl, data: {} });
    });

    it('is refused at its own address, and Cancel sends nothing', async () => {
        renderKit(<MoneyHome {...home} />);
        await press('Say no: Give money back, 3,000৳');
        await press('Cancel', dialog());
        expect(post).not.toHaveBeenCalled();

        await press('Say no: Give money back, 3,000৳');
        await press('Say no', dialog());
        expect(sent().url).toBe(asked.refuseUrl);
    });

    it('says after a no-show what a no leaves: the share of the rule', async () => {
        renderKit(
            <MoneyHome
                {...home}
                waiting={{
                    rows: [{ ...asked, asks: 'no_show' }],
                    hasMore: false,
                }}
            />,
        );
        await press(`Say no: ${w('en', 'money_office.asks.no_show')}, 3,000৳`);

        expect(
            dialog().getByText(
                w('en', 'money_office.waiting.refuse_no_show_body'),
            ),
        ).toBeInTheDocument();
    });

    it('has no button for the one who asked, and says why', () => {
        renderKit(
            <MoneyHome
                {...home}
                waiting={{ rows: [ofMyOwn], hasMore: true }}
            />,
        );

        expect(
            screen.getByText(w('en', 'money_office.why_not.asked_yourself')),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /^Agree/ })).toBeNull();
        expect(
            screen.getByText(w('en', 'money_office.waiting.more')),
        ).toBeInTheDocument();
    });

    it.each([
        [
            'a new sum',
            [{ ...asked, id: 'w-new', amountTaka: 2500, approveUrl: '/new' }],
        ],
        ['a new sum of the same row', [{ ...asked, amountTaka: 2500 }]],
        ['nothing any more', []],
    ])(
        'closes when the row that was pressed is gone, says why, and asks anew: %s',
        async (_what, rows) => {
            const { rerender } = renderKit(<MoneyHome {...home} />);
            await press('Agree: Give money back, 3,000৳');
            await press('Agree', dialog());
            // The server said no, and the page has the rows of now.
            const why = 'The sum has changed. Look at it again.';
            setAdminPage('/admin/money', {
                permissions: RIGHTS,
                errors: { form: why },
            });
            act(() => sent().options.onFinish?.());
            rerender(
                <MoneyHome {...home} waiting={{ rows, hasMore: false }} />,
            );

            expect(screen.queryByRole('alertdialog')).toBeNull();
            expect(screen.getByText(why)).toBeInTheDocument();
            // The new sum needs a press of its own.
            expect(post).toHaveBeenCalledTimes(1);
            expect(
                screen.queryAllByRole('button', {
                    name: 'Agree: Give money back, 2,500৳',
                }),
            ).toHaveLength(rows.length);
        },
    );

    it('says in the dialog that the server failed, and keeps it open', async () => {
        renderKit(<MoneyHome {...home} />);
        await press('Agree: Give money back, 3,000৳');
        await press('Agree', dialog());
        act(() => {
            sent().options.onHttpException?.({ status: 500 });
            sent().options.onFinish?.();
        });

        expect(
            dialog().getByText(w('en', 'money_office.server_failed')),
        ).toBeInTheDocument();
    });
});

describe('the first page', () => {
    it('links to the refunds only when there are some and the person may', () => {
        renderKit(<MoneyHome {...home} />);
        expect(
            screen.getByRole('link', { name: 'Open: Held payments' }),
        ).toHaveAttribute('href', home.urls.held);
        expect(screen.queryByRole('link', { name: /Differences/ })).toBeNull();
    });

    it('shows no way to the refunds without the right', () => {
        setAdminPage('/admin/money', { permissions: ['payments.ledger.read'] });
        renderKit(
            <MoneyHome {...home} urls={{ ...home.urls, refunds: null }} />,
        );
        expect(screen.queryByRole('link', { name: 'Refunds' })).toBeNull();
        expect(screen.queryByRole('link', { name: /Patients who/ })).toBeNull();
    });
});

describe('the payments', () => {
    it('are looked for by their whole number', async () => {
        setAdminPage('/admin/money/payments', { permissions: RIGHTS });
        renderKit(<FinancePayments {...payments} />);
        await userEvent.type(
            screen.getByRole('searchbox'),
            '  DR270114P7K2M9QX4T {Enter}',
        );

        expect(get.mock.lastCall?.slice(0, 2)).toEqual([
            '/admin/money/payments',
            { filter: { number: 'DR270114P7K2M9QX4T' } },
        ]);
    });

    it('are shown by state, and say when there is none', async () => {
        renderKit(<FinancePayments payments={listOf([])} />);
        expect(screen.getByText('No payment here')).toBeInTheDocument();
        await userEvent.selectOptions(
            screen.getByRole('combobox', { name: 'State' }),
            'Held',
        );

        expect(get.mock.lastCall?.[1]).toEqual({
            filter: { status: 'on_hold' },
        });
    });
});

describe('a held payment', () => {
    it('is let through with a reason, and says that a second person is asked', async () => {
        renderKit(<FinancePayment {...heldPayment} />);
        await press('Let it through');
        expect(
            dialog().getByText(w('en', 'money_office.needs_second')),
        ).toBeInTheDocument();
        expect(
            dialog().getByRole('button', { name: 'Let it through' }),
        ).toBeDisabled();
        await write(NOTE);
        await press('Let it through', dialog());

        expect(sent()).toMatchObject({
            url: heldPayment.held?.releaseUrl,
            data: { note: NOTE },
        });
    });

    it('of a wrong amount can only go back, and names both sums', () => {
        renderKit(<FinancePayment {...wrongAmount} />);

        expect(
            screen.getByText(/The bank has 500৳ and 50 paisa/),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Let it through' }),
        ).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Send it back' }),
        ).toBeInTheDocument();
    });
});

describe('a refund by hand', () => {
    const go = async () => {
        await press('Go on');
        await write(NOTE);
        await press('Give it back', dialog());
    };

    it('sends everything that is left as nothing named, with the sum the page showed', async () => {
        renderKit(<FinancePayment {...onePayment} />);
        await go();

        expect(sent()).toMatchObject({
            url: '/admin/money/refunds',
            data: {
                checkout: 'c-1',
                reason: 'complaint',
                note: NOTE,
                taka: null,
                we_alone: true,
                left: 3000,
            },
        });
    });

    it('sends a part, the other reason and who bears it', async () => {
        renderKit(<FinancePayment {...onePayment} />);
        await userEvent.click(screen.getByRole('radio', { name: 'A part' }));
        await userEvent.type(
            screen.getByRole('textbox', { name: /Amount in taka/ }),
            '250',
        );
        await userEvent.click(
            screen.getByRole('radio', { name: 'Our own decision' }),
        );
        await userEvent.click(
            screen.getByRole('radio', { name: /As the rule/ }),
        );
        await press('Go on');
        expect(
            dialog().queryByText(w('en', 'money_office.needs_second')),
        ).toBeNull();
        await write(NOTE);
        await press('Give it back', dialog());

        expect(sent().data).toMatchObject({
            reason: 'admin',
            taka: 250,
            we_alone: false,
        });
    });

    it.each(['0', '3001', ''])(
        'does not go on with "%s", and says what is possible',
        async (typed) => {
            renderKit(<FinancePayment {...onePayment} />);
            await userEvent.click(
                screen.getByRole('radio', { name: 'A part' }),
            );
            const box = screen.getByRole('textbox', { name: /Amount in taka/ });

            if (typed !== '') {
                await userEvent.type(box, typed);
            }

            await press('Go on');
            expect(screen.queryByRole('alertdialog')).toBeNull();
            expect(
                screen.getByText('Write a whole number from 1 to 3,000.'),
            ).toBeInTheDocument();
        },
    );

    it('is borne by us alone before the consult is over', () => {
        renderKit(
            <FinancePayment
                {...onePayment}
                handRefund={{
                    ...onePayment.handRefund!,
                    canBeShared: false,
                }}
            />,
        );
        expect(
            screen.getByText(w('en', 'money_office.hand.only_we')),
        ).toBeInTheDocument();
        expect(screen.queryByRole('radio', { name: /As the rule/ })).toBeNull();
    });
});

describe('a refund that stands still', () => {
    beforeEach(() => {
        renderKit(<FinanceRefunds {...refunds} />);
    });

    it('is sent again without a note', async () => {
        await press(/^Send it again: 500৳/);
        await press('Send it again', dialog());
        expect(sent()).toMatchObject({ url: triesOver.againUrl, data: {} });
    });

    it('goes into the wallet with the yes of the patient', async () => {
        await press(/^Into the wallet: 500৳/);
        await write('The patient said yes on the phone.');
        await press('Into the wallet', dialog());
        expect(sent()).toMatchObject({
            url: triesOver.toWalletUrl,
            data: { note: 'The patient said yes on the phone.' },
        });
    });

    it('waits for a choice before the word of the panel is sent', async () => {
        await userEvent.click(
            screen.getAllByRole('button', { name: /^The bank says: 500৳/ })[0],
        );
        await write('Seen in the panel today.');
        await press('Send', dialog());
        expect(post).not.toHaveBeenCalled();

        await userEvent.click(
            dialog().getByRole('radio', { name: 'It has arrived' }),
        );
        await press('Send', dialog());
        expect(sent()).toMatchObject({
            url: '/admin/money/refunds/f-3/panel',
            data: { arrived: true, note: 'Seen in the panel today.' },
        });
    });
});

describe('a patient who asks', () => {
    it('is answered with a sentence', async () => {
        renderKit(<FinanceRefunds {...refunds} request={request} />);
        expect(screen.getByText(request.reason)).toBeInTheDocument();
        await press('Answer without a refund');
        await write('We called you, all is well now.');
        await press('Send the answer', dialog());

        expect(sent()).toMatchObject({
            url: request.answerUrl,
            data: { note: 'We called you, all is well now.' },
        });
    });

    it('is not answered by the own side', () => {
        renderKit(
            <FinanceRefunds
                {...refunds}
                leftShares={{ rows: [], hasMore: false }}
                request={{ ...request, answerUrl: null }}
            />,
        );
        expect(
            screen.queryByRole('button', { name: 'Answer without a refund' }),
        ).toBeNull();
        expect(
            screen.getByText(w('en', 'money_office.why_not.own_side')),
        ).toBeInTheDocument();
    });
});

it('on the page of a second payment says which payment the sum is from', () => {
    const words =
        'This sum is from the payment that counts, not from this second one.';
    const { unmount } = renderKit(<FinancePayment {...onePayment} />);
    expect(screen.queryByText(words)).toBeNull();
    unmount();
    renderKit(<FinancePayment {...onePayment} payment={twice} />);

    expect(screen.getByText(words)).toBeVisible();
});
