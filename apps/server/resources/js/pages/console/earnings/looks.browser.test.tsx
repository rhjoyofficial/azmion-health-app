// The money of a doctor in the real browser: nothing wider than a phone of 360 with text of 130 %, axe with the contrast rule on,
// and targets of 44 px.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, tooSmall } from '@/kit/test/browser-shots';
import PayoutAccount from './account';
import Earnings from './index';
import { account, belowZero, earnings } from './samples';

const props = {
    auth: {
        user: { id: 'u', name: 'Dr Shirin Akter' },
        permissions: ['payments.withdrawals.request'],
    },
};

const pages: Record<string, { url: string; node: ReactElement }> = {
    earnings: { url: '/console/earnings', node: <Earnings {...earnings} /> },
    'below zero': {
        url: '/console/earnings',
        node: <Earnings {...belowZero} />,
    },
    account: {
        url: '/console/earnings/account',
        node: <PayoutAccount {...account} />,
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
