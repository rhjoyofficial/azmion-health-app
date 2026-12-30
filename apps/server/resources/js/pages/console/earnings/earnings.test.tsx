// The own money of a doctor (plan-WP-13 decisions 37 to 39): what stands there, what a press sends, and that
// a number of an account is never shown whole.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import PayoutAccount from './account';
import Earnings from './index';
import { account, asked, belowZero, earnings } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router).post;
// A PUT leaves through `visit` (kit/auth/step-up-dialog.tsx).
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router).visit;
const press = (
    name: string,
    inside: Pick<typeof screen, 'getByRole'> = screen,
) => userEvent.click(inside.getByRole('button', { name }));
const dialog = () => within(screen.getByRole('alertdialog'));

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/console/earnings');
});

const pages: Record<string, ReactElement> = {
    'the sums': <Earnings {...earnings} />,
    'below zero': <Earnings {...belowZero} />,
    'the account': <PayoutAccount {...account} />,
    'a stopped account': <PayoutAccount {...account} saveUrl={null} />,
    'no account yet': <PayoutAccount {...account} account={null} />,
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the own money, %s',
    (_name, { locale, theme }) => {
        it.each(Object.keys(pages))(
            '%s has words for everything and is axe clean',
            async (name) => {
                applyTheme(theme);
                const { container } = renderKit(pages[name], { locale });

                expect(container.textContent).not.toMatch(/earnings\.[a-z]/);
                await expectNoAxeViolations(container);
            },
        );
    },
);

describe('a withdrawal', () => {
    it('is asked for with all that is ready, or less', async () => {
        renderKit(<Earnings {...earnings} />);
        await press(w('en', 'earnings.withdraw.button'));
        const amount = dialog().getByRole('textbox');
        await userEvent.clear(amount);
        await userEvent.type(amount, '1500');
        await press(w('en', 'earnings.withdraw.send'), dialog());

        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            earnings.withdrawUrl,
            { amount_taka: 1500 },
        ]);
    });

    it('sends no sum that is more than there is', async () => {
        renderKit(<Earnings {...earnings} />);
        await press(w('en', 'earnings.withdraw.button'));
        const amount = dialog().getByRole('textbox');
        await userEvent.clear(amount);
        await userEvent.type(amount, '5001');
        await userEvent.tab();
        await press(w('en', 'earnings.withdraw.send'), dialog());

        expect(post).not.toHaveBeenCalled();
    });

    it('is taken back after one more question', async () => {
        renderKit(<Earnings {...earnings} />);
        await press(w('en', 'earnings.cancel.button_of', { taka: '2,000৳' }));
        expect(post).not.toHaveBeenCalled();
        await press(w('en', 'earnings.cancel.button'), dialog());

        expect(post.mock.calls[0][0]).toBe(asked.cancelUrl);
    });

    it('says what is missing, and has no button for it', () => {
        renderKit(<Earnings {...belowZero} />);

        expect(
            screen.queryByRole('button', {
                name: w('en', 'earnings.withdraw.button'),
            }),
        ).toBeNull();
        expect(
            screen.getByText(
                w('en', 'earnings.withdraw.missing', {
                    missing: '1,300৳',
                    minimum: '1,000৳',
                }),
            ),
        ).toBeInTheDocument();
    });
});

describe('the account', () => {
    it('is typed anew as a whole, the old number is never filled in', async () => {
        renderKit(<PayoutAccount {...account} />);
        const number = screen.getByLabelText(
            new RegExp(w('en', 'earnings.account.number')),
        );
        expect(number).toHaveValue('');
        await userEvent.type(number, '9999999999');
        await press(w('en', 'earnings.account.save'));

        expect(visit).toHaveBeenCalledExactlyOnceWith(
            account.saveUrl,
            expect.objectContaining({
                method: 'put',
                data: {
                    method: 'bank',
                    holder: 'Shirin Akter',
                    provider: 'City Bank',
                    branch: 'Dhanmondi',
                    number: '9999999999',
                },
            }),
        );
    });

    it('has no form while the office has to speak to the doctor first', () => {
        renderKit(<PayoutAccount {...account} saveUrl={null} />);

        expect(screen.queryByRole('textbox')).toBeNull();
        expect(
            screen.getByText(w('en', 'earnings.problem.account_stopped')),
        ).toBeInTheDocument();
    });
});
