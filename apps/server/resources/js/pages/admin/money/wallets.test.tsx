// Wallets and open amounts for finance (plan-WP-13 decisions 29, 30 and 33): what a press sends and what stands there before it.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { STEP_UP, answer } from '@/kit/test/accounts-admin';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import FinanceDues from './dues';
import FinancePayment from './payment';
import {
    askedOut,
    dues,
    onePayment,
    openDue,
    paidOut,
    payouts,
    toPayOut,
    unclearOut,
} from './samples';
import FinanceWalletPayouts from './wallet-payouts';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const NOTE = 'The names were compared.';
const RIGHTS = [
    'payments.ledger.read',
    'payments.refunds.issue',
    'payments.dues.read',
    'payments.balances.adjust',
];
const sent = () => {
    const [url, data] = post.mock.lastCall ?? [];

    return { url, data };
};
const press = (
    name: string | RegExp,
    inside: Pick<typeof screen, 'getByRole'> = screen,
) => userEvent.click(inside.getByRole('button', { name }));
const dialog = () => within(screen.getByRole('alertdialog'));
const write = (text: string) =>
    userEvent.type(dialog().getByRole('textbox'), text);
const word = (key: string) => w('en', `money_office.${key}`);
const adjustUrl = '/admin/money/wallets/u-1/adjust';
const withWallet = (
    <FinancePayment
        {...onePayment}
        handRefund={null}
        wallet={{ freeTaka: 300, aloneUpToTaka: 2000, adjustUrl }}
    />
);
const only = (row: typeof askedOut) => (
    <FinanceWalletPayouts
        {...payouts}
        open={{ rows: [row], hasMore: false }}
        payouts={{ ...payouts.payouts, data: [] }}
    />
);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/money/wallet-payouts', { permissions: RIGHTS });
});

const pages: Record<string, ReactElement> = {
    'the open amounts': <FinanceDues {...dues} />,
    'the money out': <FinanceWalletPayouts {...payouts} />,
    'the wallet of a payer': withWallet,
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    '%s',
    (_name, { locale, theme }) => {
        it.each(Object.keys(pages))(
            '%s is axe clean and shows no key of a word',
            async (name) => {
                applyTheme(theme);
                const { container } = renderKit(pages[name], { locale });
                expect(container).not.toHaveTextContent(/money_office\./);
                await expectNoAxeViolations(container);
            },
        );
    },
);

it('has a tab for each page that this colleague may open', () => {
    renderKit(<FinanceDues {...dues} />);
    const tabs = () =>
        within(screen.getByRole('navigation', { name: word('nav.label') }))
            .getAllByRole('link')
            .map((link) => link.textContent);

    expect(tabs()).toEqual(
        ['home', 'payments', 'refunds', 'dues', 'payouts', 'ledger'].map(
            (key) => word(`nav.${key}`),
        ),
    );
});

describe('an open amount', () => {
    it('is let go with a reason', async () => {
        renderKit(<FinanceDues {...dues} />);
        await press(/^Let it go: 200৳/);
        await write(NOTE);
        await press(word('dues.waive'), dialog());

        expect(sent()).toEqual({ url: openDue.waiveUrl, data: { note: NOTE } });
    });

    it('has one button on this page, and the others say why not', () => {
        renderKit(<FinanceDues {...dues} />);

        expect(
            screen.getAllByRole('button', { name: /^Let it go/ }),
        ).toHaveLength(1);
        for (const key of ['dues.at_bank', 'dues.asked', 'why_not.own_side']) {
            expect(screen.getByText(word(key))).toBeInTheDocument();
        }
    });
});

describe('money out of a wallet', () => {
    it('is asked for with both names in front of the eyes', async () => {
        renderKit(only(askedOut));
        expect(screen.getByText('ends in 0123')).toBeInTheDocument();
        await press(/^Ask to pay it/);
        expect(
            dialog().getByText(askedOut.accountName as string),
        ).toBeInTheDocument();
        await write(NOTE);
        await press(word('payouts.pay'), dialog());

        expect(sent()).toEqual({
            url: askedOut.askUrl,
            data: { what: 'pay', note: NOTE },
        });
    });

    it('is refused by one person, without a sentence', async () => {
        renderKit(only(askedOut));
        await press(/^Say no/);
        await press(word('payouts.refuse'), dialog());

        expect(sent()).toEqual({ url: askedOut.refuseUrl, data: {} });
    });

    it('shows the whole number of one account after a press, and says why when it does not come', async () => {
        const ask = vi.spyOn(globalThis, 'fetch');
        ask.mockResolvedValueOnce(
            Response.json(
                { code: 'nothing_waits', detail: 'It is over.' },
                { status: 409 },
            ),
        ).mockResolvedValueOnce(
            Response.json({
                bank: 'Sample Bank',
                branch: 'Mirpur',
                number: '1234567890123',
            }),
        );
        renderKit(only(toPayOut));
        expect(screen.getByText('ends in 0123')).toBeInTheDocument();
        expect(ask).not.toHaveBeenCalled();

        await press(/^Show the whole number/);
        expect(await screen.findByText('It is over.')).toBeInTheDocument();
        await press(/^Show the whole number/);
        expect(await screen.findByText('1234567890123')).toBeInTheDocument();
        expect(screen.getByText('Sample Bank, Mirpur')).toBeInTheDocument();
        expect(screen.queryByText('It is over.')).toBeNull();
        expect(ask).toHaveBeenCalledTimes(2);
        expect(ask.mock.lastCall?.[0]).toBe(toPayOut.accountUrl);
        ask.mockRestore();
    });

    it('asks for the PIN before the number, and shows it after, without a second press', async () => {
        setAdminPage('/admin/money/wallet-payouts', {
            permissions: RIGHTS,
            stepUp: STEP_UP,
        });
        const ask = vi.spyOn(globalThis, 'fetch');
        ask.mockResolvedValueOnce(
            Response.json(
                { code: 'step_up_required', detail: 'Confirm it is you.' },
                { status: 403 },
            ),
        ).mockResolvedValueOnce(
            Response.json({
                bank: 'Sample Bank',
                branch: 'Mirpur',
                number: '1234567890123',
            }),
        );
        renderKit(only(toPayOut));
        await press(/^Show the whole number/);
        const box = await screen.findByRole('alertdialog', {
            name: 'Confirm it is you',
        });
        // The box says it all: no refusal stands behind it.
        expect(screen.queryByText('Confirm it is you.')).toBeNull();
        expect(ask).toHaveBeenCalledTimes(1);

        await userEvent.type(
            box.querySelector('input') as HTMLInputElement,
            '482913',
        );
        expect(sent()).toEqual({ url: STEP_UP.url, data: { pin: '482913' } });
        answer('post', { problem: null });
        expect(await screen.findByText('1234567890123')).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(ask).toHaveBeenCalledTimes(2);
        ask.mockRestore();
    });

    it('is written down as paid with the number of the bank, never without', async () => {
        renderKit(only(toPayOut));
        await press(/^It is paid/);
        await press(word('payouts.paid'), dialog());
        expect(post).not.toHaveBeenCalled();
        expect(
            dialog().getByText(word('payouts.reference_wrong')),
        ).toBeInTheDocument();

        await write('BEFTN 4711');
        await press(word('payouts.paid'), dialog());
        expect(sent()).toEqual({
            url: toPayOut.paidUrl,
            data: { reference: 'BEFTN 4711' },
        });
    });

    it.each([
        ['It cannot be paid', toPayOut, 'failed'],
        ['The bank sent it back', paidOut, 'returned'],
    ] as const)('%s: a second person is asked', async (name, row, what) => {
        renderKit(only(row));
        await press(new RegExp(`^${name}`));
        await write(NOTE);
        await press(name, dialog());

        expect(sent()).toEqual({ url: row.askUrl, data: { what, note: NOTE } });
    });

    it('is looked up in the panel of the bank when nobody knows', async () => {
        renderKit(only(unclearOut));
        await press(new RegExp(`^${word('stuck.panel').replace('?', '\\?')}`));
        await userEvent.click(
            dialog().getByRole('radio', { name: word('stuck.not_arrived') }),
        );
        await write(NOTE);
        await press(word('stuck.send_answer'), dialog());

        expect(sent()).toEqual({
            url: unclearOut.panelUrl,
            data: { arrived: false, note: NOTE },
        });
    });
});

describe('the wallet of a payer', () => {
    it('gets goodwill', async () => {
        renderKit(withWallet);
        await userEvent.type(screen.getByLabelText(/How much, in taka/), '250');
        await press(word('wallet.go'));
        await write(NOTE);
        await press(word('wallet.go'), dialog());

        expect(sent()).toEqual({
            url: adjustUrl,
            data: { direction: 'up', taka: 250, note: NOTE },
        });
    });

    it('never gives more than there is', async () => {
        renderKit(withWallet);
        await userEvent.click(
            screen.getByRole('radio', { name: word('wallet.down') }),
        );
        await userEvent.type(screen.getByLabelText(/How much, in taka/), '301');
        await press(word('wallet.go'));

        expect(
            screen.getByText('Only 300৳ is in the wallet.'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('has no form for a colleague without the right', () => {
        renderKit(<FinancePayment {...onePayment} />);

        expect(screen.queryByText(word('wallet.title'))).toBeNull();
    });
});
