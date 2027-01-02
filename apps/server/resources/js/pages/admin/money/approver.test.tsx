// What an approver reads (spec/03 RL-12): the server sends no payer and no wallet, so the pages say nothing of one.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import FinanceDues from './dues';
import FinancePayment from './payment';
import { listOf, onePayment, openDue } from './samples';

const { payerName: _payer, ...payment } = onePayment;
const { payerName: _debtor, ...due } = openDue;
const pages = {
    'one payment': (
        <FinancePayment {...payment} handRefund={null} wallet={null} />
    ),
    'the dues': (
        <FinanceDues
            dues={listOf([{ ...due, waiveUrl: null }])}
            aloneUpToTaka={2000}
        />
    ),
};

beforeEach(() => {
    setAdminPage('/admin/money', {
        permissions: ['payments.ledger.read', 'payments.dues.read'],
    });
});

describe('the pages of the approver', () => {
    it('show a payment without a word about the payer', () => {
        renderKit(pages['one payment'], { locale: 'en' });
        expect(screen.getByText(payment.payment.tranId)).toBeInTheDocument();
        expect(screen.queryByText('Paid by')).toBeNull();
        expect(screen.queryByText(/No name/)).toBeNull();
    });

    it('show a due without a word about who owes it', () => {
        renderKit(pages['the dues'], { locale: 'en' });
        expect(screen.getByRole('article')).toBeInTheDocument();
        expect(screen.queryByText(/Owed by|No name/)).toBeNull();
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the pages of the approver, %s',
    (_name, { locale, theme }) => {
        it.each(Object.keys(pages) as (keyof typeof pages)[])(
            '%s is axe clean',
            async (name) => {
                applyTheme(theme);
                const { container } = renderKit(pages[name], { locale });
                await expectNoAxeViolations(container);
            },
        );
    },
);
