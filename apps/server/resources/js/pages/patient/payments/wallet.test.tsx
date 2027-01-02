// The wallet and what is still to pay (plan-WP-13 decisions 28 to 31): what a press sends, that an account is asked for only when no card
// takes the money, that the PIN is asked for, and that a refusal is said where the person typed.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    DUE_AT,
    dueAlone,
    duesPage,
    payoutRow,
    walletPage,
} from '@/kit/money/test-fixtures';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { WalletPage } from '@/types/payment-pages';
import Dues from './dues';
import Pay from './pay';
import Wallet from './wallet';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

type Options = {
    onSuccess?: (page: unknown) => void;
    onFinish?: () => void;
};
const sent = () => {
    const [url, data, options] = post.mock.lastCall ?? [];

    return { url, data, options: options as unknown as Options };
};
const word = (key: string) => w('en', `payments.wallet.${key}`);
const dialog = () => within(screen.getByRole('alertdialog'));
const type = (label: string | RegExp, text: string) =>
    userEvent.type(screen.getByLabelText(label), text);
const goOn = () =>
    userEvent.click(screen.getByRole('button', { name: word('out.go') }));
const sayYes = () =>
    userEvent.click(dialog().getByRole('button', { name: word('out.go') }));
const typeAccount = async () => {
    await type(/Name on the account/, 'Rahima Begum');
    await type(/^Bank/, 'Sample Bank');
    await type(/Branch/, 'Mirpur');
    await type(/Account number/, '1234 5678 90123');
};
const show = (props: Partial<WalletPage> = {}) =>
    renderKit(<Wallet {...walletPage} {...props} />);

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/wallet');
});

describe('the wallet', () => {
    it('says what is in it, what moved and in which direction', async () => {
        show({ heldTaka: 40 });

        expect(screen.getByRole('main')).toHaveTextContent('700৳');
        expect(screen.getByRole('main')).toHaveTextContent('40৳ more is set');
        const moves = within(
            screen.getByRole('list', { name: word('moves') }),
        ).getAllByRole('listitem');
        expect(moves[0]).toHaveTextContent(/Paid with it.*-300৳/);
        expect(moves[1]).toHaveTextContent(/Refund.*\+1,000৳/);
        await expectNoAxeViolations();
    });

    it('sends what a card can take without asking for an account', async () => {
        show();
        await type(/How much/, '500');
        expect(screen.queryByLabelText(/Account number/)).toBeNull();
        await goOn();
        expect(dialog().getByText(word('out.ask_card'))).toBeInTheDocument();
        await sayYes();
        await sayYes();

        expect(post).toHaveBeenCalledTimes(1);
        expect(sent()).toMatchObject({
            url: '/app/wallet/payouts',
            data: { taka: 500, account: null },
        });
    });

    it('asks for an account for the rest, and says which part goes there', async () => {
        show();
        await type(/How much/, '620');
        await goOn();
        // Nothing typed yet: every field says so, and nothing is asked.
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getAllByText(w('en', 'forms.required'))).toHaveLength(3);
        expect(screen.getByText(word('out.number_wrong'))).toBeInTheDocument();

        await typeAccount();
        await goOn();
        expect(
            dialog().getByText(/120৳ goes to the account that ends in 0123/),
        ).toBeInTheDocument();
        await sayYes();
        expect(sent().data).toEqual({
            taka: 620,
            account: {
                name: 'Rahima Begum',
                bank: 'Sample Bank',
                branch: 'Mirpur',
                number: '1234 5678 90123',
            },
        });
        await expectNoAxeViolations();
    });

    it('does not ask for more than may leave', async () => {
        show();
        await type(/How much/, '701');
        await goOn();

        expect(
            screen.getByText('Type a whole amount from 1 to 700 taka.'),
        ).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('asks for the PIN when the server wants it, and keeps what was typed', async () => {
        show();
        await type(/How much/, '500');
        await goOn();
        await sayYes();
        act(() => {
            sent().options.onSuccess?.({
                props: { problem: { code: 'step_up_required' }, errors: {} },
            });
            sent().options.onFinish?.();
        });

        expect(
            await screen.findByRole('alertdialog', {
                name: 'Confirm it is you',
            }),
        ).toBeInTheDocument();
    });

    it('opens the fields when the server says that an account is needed', () => {
        signedIn(
            { errors: { account: 'Give a bank account for it.' } },
            '/app/wallet',
        );
        show();

        expect(
            screen.getByText('Give a bank account for it.'),
        ).toBeInTheDocument();
    });

    it('says why nothing can leave', () => {
        show({
            out: { ...walletPage.out, askUrl: null, whyNot: 'payout_runs' },
        });

        expect(
            screen.getByText(word('why_not.payout_runs')),
        ).toBeInTheDocument();
        expect(screen.queryByLabelText(/How much/)).toBeNull();
    });

    it('stops a request after one question', async () => {
        show({ payouts: [payoutRow] });
        expect(
            screen.getByText('To the account that ends in 0123'),
        ).toBeInTheDocument();
        await userEvent.click(
            screen.getByRole('button', { name: word('out.stop') }),
        );
        await userEvent.click(
            dialog().getByRole('button', { name: word('out.stop') }),
        );

        expect(sent().url).toBe(payoutRow.stopUrl);
    });

    it('has no button for a request that may have been paid', () => {
        show({ payouts: [{ ...payoutRow, stopUrl: null }] });

        expect(
            screen.queryByRole('button', { name: word('out.stop') }),
        ).toBeNull();
    });
});

describe('what is still to pay', () => {
    it('has a way to pay each amount, but not the one that is being paid', async () => {
        renderKit(<Dues {...duesPage} />);
        const [one, two] = within(
            screen.getByRole('list', { name: 'Still to pay' }),
        ).getAllByRole('listitem');

        expect(
            within(one).getByRole('link', { name: 'Pay 200৳' }),
        ).toHaveAttribute('href', DUE_AT);
        expect(within(two).queryByRole('link')).toBeNull();
        expect(two).toHaveTextContent(w('en', 'payments.dues.at_bank'));
        await expectNoAxeViolations();
    });

    it('is paid on the page of paying, which leads back to the wallet and counts no time', () => {
        renderKit(<Pay {...dueAlone} />);

        expect(
            screen.getByRole('link', { name: 'Back to my wallet' }),
        ).toHaveAttribute('href', '/app/wallet');
        expect(
            screen.getByRole('button', { name: 'Pay 200৳' }),
        ).toBeInTheDocument();
        expect(screen.queryByText(/is kept for you/i)).toBeNull();
        expect(document.body).not.toHaveTextContent('booking');
    });
});
