// The office pages about codes and steps in the real browser: nothing wider than a phone of 360 with text of 130 %, axe with the contrast rule on, and targets of 44 px.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, tooSmall } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import Coupons from './coupons';
import { page, steps } from './samples';
import Steps from './steps';

const props = {
    auth: {
        user: { id: 'u', name: 'Rafiq Hasan' },
        permissions: ['perks.settings.manage', 'settings.edit'],
    },
};
const COUPONS = '/admin/perks/coupons';
const pages: Record<string, { url: string; node: ReactElement }> = {
    codes: { url: COUPONS, node: <Coupons {...page} /> },
    steps: { url: '/admin/perks/steps', node: <Steps {...steps} /> },
};

describe.each(Object.entries(pages))('%s', (_name, { url, node }) => {
    it.each(
        combinations.flatMap((look) =>
            [360, 1440].map((width) => ({ ...look, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await browser.viewport(width, 900);
        await renderKitPage(node, { theme, locale, url, props });

        expectFits(width);
        await expectNoAxeViolationsAll();
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with text of 130 %%, targets for a finger, %s',
        async (locale) => {
            await browser.viewport(360, 800);
            await renderKitPage(node, { locale, url, props, largeText: true });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );
});

it.each(['bn', 'en'] as const)(
    'the form for a new code fits a phone, %s',
    async (locale) => {
        await browser.viewport(360, 800);
        await renderKitPage(<Coupons {...page} />, {
            locale,
            url: COUPONS,
            props,
            largeText: true,
        });
        await userEvent.click(
            browser.getByRole('button', {
                name: w(locale, 'perks_admin.coupons.new'),
                exact: true,
            }),
        );

        expectFits(360);
        expect(tooSmall()).toEqual([]);
        await expectNoAxeViolationsAll();
    },
);
