// The finance pages in the real browser: nothing wider than a phone of 360 with text of 130 %, axe with
// the contrast rule on, targets of 44 px, and a picture of each to look at.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import MoneyHome from './index';
import FinancePayment from './payment';
import FinancePayments from './payments';
import FinanceRefunds from './refunds';
import {
    asked,
    heldPayment,
    home,
    onePayment,
    payments,
    refunds,
    request,
    wrongAmount,
} from './samples';

const props = {
    auth: {
        user: { id: 'u', name: 'Rafiq Hasan' },
        permissions: ['payments.ledger.read', 'payments.refunds.issue'],
    },
};

const pages: Record<string, { url: string; node: ReactElement }> = {
    home: { url: '/admin/money', node: <MoneyHome {...home} /> },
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

it.each(combinations)(
    'the question before money goes back, on a phone, $theme, $locale',
    async ({ theme, locale }) => {
        await page.viewport(360, 800);
        await renderKitPage(<FinancePayment {...onePayment} />, {
            theme,
            locale,
            url: '/admin/money/payments/p-1',
            props,
        });
        await userEvent.click(
            page.getByRole('button', { name: w(locale, 'money_office.hand.go') }),
        );

        await expect.element(page.getByRole('alertdialog')).toBeInTheDocument();
        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(
            `W13-money-ask-360-${locale}-${theme}.png`,
            360,
            'wp-09',
        );
    },
);
