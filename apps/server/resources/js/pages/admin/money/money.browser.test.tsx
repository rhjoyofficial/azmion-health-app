// The finance pages in the real browser: nothing wider than a phone of 360 with text of 130 %, axe with
// the contrast rule on, targets of 44 px, and a picture of each to look at.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { onePage } from '../bookings/samples';
import OfficeBooking from '../bookings/show';
import FinanceDues from './dues';
import MoneyHome from './index';
import FinancePayment from './payment';
import FinancePayments from './payments';
import FinanceRefunds from './refunds';
import {
    asked,
    dues,
    heldPayment,
    home,
    nights,
    onePayment,
    payments,
    payouts,
    refunds,
    request,
    wrongAmount,
} from './samples';
import FinanceWalletPayouts from './wallet-payouts';

const props = {
    auth: {
        user: { id: 'u', name: 'Rafiq Hasan' },
        permissions: [
            'payments.ledger.read',
            'payments.refunds.issue',
            'payments.dues.read',
            'payments.balances.adjust',
        ],
    },
};

/** The page of one booking, with the button of support. */
const booking = (
    <OfficeBooking
        {...onePage}
        askRefundUrl="/admin/money/checkouts/c-1/refund-request"
    />
);

const pages: Record<string, { url: string; node: ReactElement }> = {
    home: { url: '/admin/money', node: <MoneyHome {...home} /> },
    ...Object.fromEntries(
        (['some left', 'limit reached', 'bank shut'] as const).map((state) => [
            `home-${state.replace(' ', '-')}`,
            {
                url: '/admin/money',
                node: (
                    <MoneyHome
                        {...home}
                        night={nights[state]}
                        differenceCount={7}
                        differencesSince="2027-01-03T20:10:00Z"
                        redDifferenceCount={2}
                    />
                ),
            },
        ]),
    ),
    payments: {
        url: '/admin/money/payments',
        node: <FinancePayments {...payments} />,
    },
    payment: {
        url: '/admin/money/payments/p-1',
        node: (
            <FinancePayment
                {...onePayment}
                waiting={[asked]}
                request={request}
            />
        ),
    },
    held: {
        url: '/admin/money/payments/p-2',
        node: <FinancePayment {...heldPayment} />,
    },
    'wrong-amount': {
        url: '/admin/money/payments/p-2',
        node: <FinancePayment {...wrongAmount} />,
    },
    refunds: {
        url: '/admin/money/refunds?request=q-1',
        node: <FinanceRefunds {...refunds} request={request} />,
    },
    booking: { url: '/admin/bookings/b-2', node: booking },
    'open-amounts': {
        url: '/admin/money/dues',
        node: <FinanceDues {...dues} />,
    },
    'wallet-payouts': {
        url: '/admin/money/wallet-payouts',
        node: <FinanceWalletPayouts {...payouts} />,
    },
    wallet: {
        url: '/admin/money/payments/p-1',
        node: (
            <FinancePayment
                {...onePayment}
                handRefund={null}
                wallet={{
                    freeTaka: 1_234_567,
                    aloneUpToTaka: 2000,
                    adjustUrl: '/x',
                }}
            />
        ),
    },
};

/** Buttons, links and boxes of the page itself that are smaller than a finger. */
function tooSmall(): string[] {
    const targets = document.querySelectorAll<HTMLElement>(
        'main button:not([role=radio]), main a[href], main select, main input:not([type=radio])',
    );

    return [...targets]
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 1 && height < 43.5;
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);
}

describe.each(Object.entries(pages))('%s', (name, { url, node }) => {
    it.each(
        combinations.flatMap((look) =>
            [360, 1440].map((width) => ({ ...look, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await renderKitPage(node, { theme, locale, url, props });

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W13-money-${name}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with text of 130 %%, targets for a finger, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await renderKitPage(node, { locale, url, props, largeText: true });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
            await shoot(
                `W13-money-${name}-360-${locale}-text130.png`,
                360,
                'wp-09',
            );
        },
    );
});

const questions = [
    {
        what: 'ask',
        node: <FinancePayment {...onePayment} />,
        url: '/admin/money/payments/p-1',
        word: 'money_office.hand.go',
    },
    {
        what: 'ask-for-patient',
        node: booking,
        url: '/admin/bookings/b-2',
        word: 'money_office.ask.open',
    },
] as const;

it.each(
    combinations.flatMap((look) =>
        questions.map((question) => ({ ...look, ...question })),
    ),
)(
    'the question on a phone, $what, $theme, $locale',
    async ({ theme, locale, what, node, url, word }) => {
        await page.viewport(360, 800);
        await renderKitPage(node, { theme, locale, url, props });
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, word),
            }),
        );

        await expect.element(page.getByRole('alertdialog')).toBeInTheDocument();
        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(
            `W13-money-${what}-360-${locale}-${theme}.png`,
            360,
            'wp-09',
        );
    },
);
