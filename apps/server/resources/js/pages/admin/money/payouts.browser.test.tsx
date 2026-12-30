// The pages about the money of doctors, the file of the bank and the books in the real browser: nothing wider than a phone of 360 with text of 130 %, axe with the contrast rule on, and targets of 44 px.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, tooSmall } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import BankFiles from './bank-files';
import { bankFiles, differences, ledger } from './bank-samples';
import Batch from './batch';
import Batches from './batches';
import Differences from './differences';
import Ledger from './ledger';
import { batch, batches, draft, gone, withdrawals } from './payout-samples';
import FinanceRefunds from './refunds';
import { leftShare, refunds } from './samples';
import Withdrawals from './withdrawals';

const props = {
    auth: {
        user: { id: 'u', name: 'Rafiq Hasan' },
        permissions: [
            'payments.ledger.read',
            'payments.refunds.issue',
            'payments.dues.read',
            'payments.balances.adjust',
            'payments.withdrawals.decide',
            'payments.payout_runs.create',
            'payments.payout_runs.approve',
            'payments.reconciliation.run',
        ],
    },
};

const pages: Record<string, { url: string; node: ReactElement }> = {
    withdrawals: {
        url: '/admin/money/withdrawals',
        node: <Withdrawals {...withdrawals} />,
    },
    batches: { url: '/admin/money/batches', node: <Batches {...batches} /> },
    'a draft': { url: '/admin/money/batches/b', node: <Batch {...draft} /> },
    'a batch': { url: '/admin/money/batches/b', node: <Batch {...batch} /> },
    'bank files': {
        url: '/admin/money/bank-files',
        node: <BankFiles {...bankFiles} />,
    },
    differences: {
        url: '/admin/money/differences',
        node: <Differences {...differences} />,
    },
    books: { url: '/admin/money/ledger', node: <Ledger {...ledger} /> },
    'shares that nobody earned': {
        url: '/admin/money/refunds',
        node: (
            <FinanceRefunds
                {...refunds}
                leftShares={{ rows: [leftShare], hasMore: false }}
            />
        ),
    },
};

describe.each(Object.entries(pages))('%s', (_name, { url, node }) => {
    it.each(
        combinations.flatMap((look) =>
            [360, 1440].map((width) => ({ ...look, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await renderKitPage(node, { theme, locale, url, props });

        expectFits(width);
        await expectNoAxeViolationsAll();
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with text of 130 %%, targets for a finger, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await renderKitPage(node, { locale, url, props, largeText: true });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );
});

it.each(['bn', 'en'] as const)(
    'the form for another account fits a phone, %s',
    async (locale) => {
        await page.viewport(360, 800);
        await renderKitPage(<Withdrawals {...withdrawals} />, {
            locale,
            url: '/admin/money/withdrawals',
            props,
            largeText: true,
        });
        const name = w(locale, 'money_office.left_account.change_of', {
            name: gone.doctorName,
        });
        await userEvent.click(page.getByRole('button', { name, exact: true }));

        expectFits(360);
        await expectNoAxeViolationsAll();
    },
);
