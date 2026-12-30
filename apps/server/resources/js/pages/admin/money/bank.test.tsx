// The finance pages about the bank and the books (plan-WP-13 decisions 41 and 43): what stands there and what
// a press sends.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import BankFiles from './bank-files';
import {
    amountDiffers,
    bankFiles,
    differences,
    ledger,
    refundUnknown,
} from './bank-samples';
import Differences from './differences';
import Ledger from './ledger';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
const NOTE = 'The bank paid it by hand on Monday.';
const say = (key: string, values: Record<string, string | number> = {}) =>
    w('en', `money_office.${key}`, values);
const csv = (size = 20) =>
    new File(['a'.repeat(size)], 'january.csv', { type: 'text/csv' });
const nothing = { limit: 20, has_more: false, next_cursor: null };
const only = (...rows: (typeof amountDiffers)[]) => (
    <Differences
        redDays={2}
        differences={{ data: rows, meta: differences.differences.meta }}
    />
);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/money/differences', {
        permissions: ['payments.ledger.read', 'payments.reconciliation.run'],
    });
});

const pages: Record<string, ReactElement> = {
    'the files': <BankFiles {...bankFiles} />,
    'no files': (
        <BankFiles {...bankFiles} files={{ data: [], meta: nothing }} />
    ),
    'the differences': <Differences {...differences} />,
    'no differences': only(),
    'the books': <Ledger {...ledger} />,
    'an empty account': (
        <Ledger {...ledger} lines={{ data: [], meta: nothing }} />
    ),
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the bank, %s',
    (_name, { locale, theme }) => {
        it.each(Object.keys(pages))(
            '%s has words for everything and is axe clean',
            async (name) => {
                applyTheme(theme);
                const { container } = renderKit(pages[name], { locale });

                expect(container.textContent).not.toMatch(
                    /money_office\.[a-z]/,
                );
                await expectNoAxeViolations(container);
            },
        );
    },
);

describe('a file of the bank', () => {
    it('goes with its days, its sum and its headings', async () => {
        renderKit(<BankFiles {...bankFiles} />);
        const file = csv();
        await userEvent.upload(
            screen.getByLabelText(new RegExp(`^${say('bank_files.file')}`)),
            file,
        );
        await userEvent.type(
            screen.getByLabelText(
                new RegExp(`^${say('bank_files.paid').replace('?', '\\?')}`),
            ),
            '490.75',
        );
        await userEvent.click(
            screen.getByRole('button', { name: say('bank_files.send') }),
        );

        expect(post.mock.lastCall?.[0]).toBe('/admin/money/bank-files');
        expect(post.mock.lastCall?.[1]).toMatchObject({
            file,
            paid: '490.75',
            number: 'Tran ID',
            amount: 'Amount',
            fee: 'Fee',
            day: '',
        });
        // Two presses are one file, and what the server refuses stands at its field.
        await userEvent.click(
            screen.getByRole('button', { name: say('bank_files.send') }),
        );
        expect(post).toHaveBeenCalledTimes(1);
        const options = post.mock.lastCall?.[2] as {
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
        };
        act(() => {
            options.onError({ file: 'Lines 3 and 4 are in the books.' });
            options.onFinish();
        });
        expect(
            screen.getByLabelText(new RegExp(`^${say('bank_files.file')}`)),
        ).toHaveAccessibleDescription(
            expect.stringContaining('Lines 3 and 4 are in the books.'),
        );
    });

    it('that is too large is not sent at all', async () => {
        renderKit(<BankFiles {...bankFiles} mostBytes={1024 * 1024} />);
        await userEvent.upload(
            screen.getByLabelText(new RegExp(`^${say('bank_files.file')}`)),
            csv(1024 * 1024 + 1),
        );
        await userEvent.click(
            screen.getByRole('button', { name: say('bank_files.send') }),
        );

        expect(
            screen.getByText(say('bank_files.too_big', { most: '1' })),
        ).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('leads to its open differences', () => {
        renderKit(<BankFiles {...bankFiles} />);

        expect(
            screen.getByRole('link', {
                name: say('bank_files.open', { count: '2' }),
            }),
        ).toHaveAttribute('href', '/admin/money/differences');
    });
});

describe('a difference', () => {
    it('shows both sums to the paisa and what usually ends it', () => {
        renderKit(only(amountDiffers));

        expect(screen.getByText(/500\.00/)).toBeInTheDocument();
        expect(screen.getByText(/400\.50/)).toBeInTheDocument();
        expect(
            screen.getByText(say('difference.amount.next')),
        ).toBeInTheDocument();
        expect(screen.getByText(say('differences.is_red'))).toBeInTheDocument();
    });

    it('ends with a sentence', async () => {
        renderKit(only(amountDiffers));
        await userEvent.click(
            screen.getByRole('button', {
                name: new RegExp(say('differences.solve'), 'i'),
            }),
        );
        const dialog = within(screen.getByRole('alertdialog'));
        await userEvent.type(dialog.getByRole('textbox'), NOTE);
        await userEvent.click(
            dialog.getByRole('button', { name: say('differences.solve') }),
        );

        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            amountDiffers.solveUrl,
            { note: NOTE },
        ]);
    });

    it('about a refund has its answer on the page of refunds', () => {
        renderKit(only(refundUnknown));

        expect(
            screen.queryByRole('button', { name: say('differences.solve') }),
        ).toBeNull();
        expect(
            screen.getByRole('link', { name: say('differences.refunds') }),
        ).toHaveAttribute('href', '/admin/money/refunds');
    });

    it('is asked for by its kind', async () => {
        renderKit(<Differences {...differences} />);
        await userEvent.selectOptions(
            screen.getByLabelText(say('differences.kind')),
            'twice',
        );

        expect(JSON.stringify(get.mock.lastCall?.slice(0, 2))).toContain(
            'twice',
        );
    });
});

describe('the books', () => {
    it('says why the bank may stand below zero, and only there', () => {
        const { unmount } = renderKit(<Ledger {...ledger} />);
        expect(screen.getByText(say('ledger.bank_hint'))).toBeInTheDocument();
        unmount();
        renderKit(<Ledger {...ledger} account="1100-gateway-clearing" />);

        expect(screen.queryByText(say('ledger.bank_hint'))).toBeNull();
    });

    it('opens another account', async () => {
        renderKit(<Ledger {...ledger} />);
        await userEvent.selectOptions(
            screen.getByLabelText(say('ledger.account')),
            '4110-consult-revenue',
        );

        expect(JSON.stringify(get.mock.lastCall?.slice(0, 2))).toContain(
            '4110-consult-revenue',
        );
    });
});
