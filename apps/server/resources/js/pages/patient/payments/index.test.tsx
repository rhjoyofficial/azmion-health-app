// "My payments": what each row says, and the empty list.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { paymentRow } from '@/kit/money/test-fixtures';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { MyPaymentRow, MyPaymentState } from '@/types/payment-pages';
import MyPayments from './index';

const list = (data: MyPaymentRow[]) => ({
    data,
    meta: { limit: 20, has_more: false, next_cursor: null },
});

beforeEach(() => signedIn({}, '/app/payments'));

describe('MyPayments', () => {
    it('says what came, what goes back and leads to the payment', async () => {
        renderKit(
            <MyPayments
                payments={list([
                    {
                        ...paymentRow,
                        state: 'partially_refunded',
                        backTaka: 250,
                    },
                ])}
            />,
        );
        const row = within(screen.getByRole('main')).getByRole('listitem');

        expect(row).toHaveTextContent('550৳');
        expect(row).toHaveTextContent('250৳ goes back to you.');
        expect(within(row).getByRole('link')).toHaveAttribute(
            'href',
            paymentRow.url,
        );
        expect(within(row).getByRole('link')).toHaveAccessibleDescription(
            /550৳/,
        );
        await expectNoAxeViolations();
    });

    it('says nothing about money back when none goes back', () => {
        renderKit(<MyPayments payments={list([paymentRow])} />);
        expect(document.body).not.toHaveTextContent('goes back');
    });

    it.each<MyPaymentState>([
        'under_way',
        'held',
        'unused',
        'not_paid',
        'paid',
        'free',
        'partially_refunded',
        'refunded',
    ])('has a word for %s', (state) => {
        renderKit(<MyPayments payments={list([{ ...paymentRow, state }])} />);
        expect(
            screen.getByText(w('en', `payments.basket.${state}`)),
        ).toBeVisible();
    });

    it('is empty with words', async () => {
        renderKit(<MyPayments payments={list([])} />);
        expect(screen.getByText(w('en', 'payments.list.empty'))).toBeVisible();
        await expectNoAxeViolations();
    });
});
