// A share that nobody earned (plan-WP-13 decision 37): who may ask, and what a press sends.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import FinanceRefunds from './refunds';
import { leftShare, refunds } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const NOTE = 'We spoke to both of them.';
const say = (key: string) =>
    w('en', `money_office.left_share.${key}`, { name: leftShare.doctorName });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/money/refunds', {
        permissions: ['payments.ledger.read', 'payments.refunds.issue'],
    });
});

it.each(['patient', 'doctor'] as const)(
    'asks a second person to give it to the %s, with a sentence',
    async (to) => {
        renderKit(<FinanceRefunds {...refunds} />);
        await userEvent.click(
            screen.getByRole('button', { name: say(`to_${to}_of`) }),
        );
        const dialog = within(screen.getByRole('alertdialog'));
        await userEvent.type(dialog.getByRole('textbox'), NOTE);
        await userEvent.click(dialog.getByRole('button', { name: say('ask') }));

        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            leftShare.askUrl,
            { to, note: NOTE },
        ]);
    },
);

it('has no buttons where somebody asked already, or for the own side', () => {
    renderKit(<FinanceRefunds {...refunds} />);

    expect(
        screen.getAllByRole('button', { name: say('to_patient_of') }),
    ).toHaveLength(1);
    expect(screen.getByText(say('waits'))).toBeInTheDocument();
});

it('is not on the page when nothing is left anywhere', () => {
    renderKit(
        <FinanceRefunds
            {...refunds}
            leftShares={{ rows: [], hasMore: false }}
        />,
    );

    expect(screen.queryByText(say('title'))).toBeNull();
});
