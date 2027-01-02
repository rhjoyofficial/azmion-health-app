// The page of one payment with the lines the server really sends (tests/Fixtures/payment-lines.json, held against the server by
// PaymentShapesTest.php). With a part from the wallet it was white: that line is below zero.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { FinancePaymentPage } from '@/types/payment-pages';
import FinancePayment from './payment';
import { gone, wanted, withdrawals } from './payout-samples';
import { onePayment } from './samples';
import Withdrawals from './withdrawals';

const { about: _about, ...shapes } = JSON.parse(
    readFileSync(resolve('tests/Fixtures/payment-lines.json'), 'utf8'),
) as { about: string } & Record<string, FinancePaymentPage['lines']>;

describe('one payment', () => {
    it.each(Object.entries(shapes))('shows every line: %s', (_, lines) => {
        setAdminPage('/admin/money/payments/p-1', {
            permissions: ['payments.ledger.read', 'payments.refunds.issue'],
        });
        renderKit(<FinancePayment {...onePayment} lines={lines} />);

        for (const { kind, taka } of lines) {
            const line = screen
                .getByText(w('en', `money_office.line.${kind}`))
                .closest('li');
            expect(line).toHaveTextContent(
                `${taka < 0 ? '-' : ''}${Math.abs(taka)}৳`,
            );
        }
    });
});

// A refund that came after the share was paid out: the next shares fill it.
describe('a doctor whose balance is below zero', () => {
    it('owes us, in words, in the requests and among those who have left', () => {
        setAdminPage('/admin/money/withdrawals', {
            permissions: ['payments.ledger.read'],
        });
        renderKit(
            <Withdrawals
                {...withdrawals}
                requests={{
                    ...withdrawals.requests,
                    data: [
                        {
                            ...wanted,
                            readyTaka: -300,
                            problem: 'payout_below_zero',
                        },
                    ],
                }}
                left={{
                    rows: [
                        {
                            ...gone,
                            readyTaka: -450,
                            problem: 'payout_below_zero',
                            askUrl: null,
                        },
                    ],
                    hasMore: false,
                }}
            />,
        );

        expect(
            screen.getByText(w('en', 'money_office.owes_us', { taka: '300৳' })),
        ).toBeInTheDocument();
        expect(
            screen.getByText(w('en', 'money_office.owes_us', { taka: '450৳' })),
        ).toBeInTheDocument();
    });

    // Finding 23: one such doctor took the list away from all the others.
    it('gets nothing, and the others can still be decided', () => {
        setAdminPage('/admin/money/withdrawals', {
            permissions: [
                'payments.ledger.read',
                'payments.withdrawals.decide',
            ],
        });
        // Names of their own: the one of the samples also stands among the requests that were agreed to.
        const below = { ...wanted, doctorName: 'Dr Below' };
        const other = { ...wanted, id: 'w-9', doctorName: 'Dr Other' };
        renderKit(
            <Withdrawals
                {...withdrawals}
                requests={{
                    ...withdrawals.requests,
                    data: [
                        {
                            ...below,
                            amountTaka: 2000,
                            readyTaka: -600,
                            // A stop is named before the balance: both stand there.
                            problem: 'payout_on_hold',
                        },
                        other,
                    ],
                }}
            />,
        );
        const button = (word: 'agree_to' | 'refuse_to', name: string) =>
            screen.queryByRole('button', {
                name: w('en', `money_office.withdrawals.${word}`, { name }),
            });

        expect(
            screen.getByText(w('en', 'money_office.owes_us', { taka: '600৳' })),
        ).toBeVisible();
        expect(screen.getByText(/Nothing can be paid out/)).toBeVisible();
        expect(button('agree_to', below.doctorName)).toBeNull();
        expect(button('refuse_to', below.doctorName)).toBeVisible();
        expect(button('agree_to', other.doctorName)).toBeVisible();
    });
});
