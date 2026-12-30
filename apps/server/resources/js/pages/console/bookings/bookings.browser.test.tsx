// The pages of the doctor's bookings in the real browser (plan-WP-12, group D; the brief of the AI came with
// plan-WP-20): nothing wider than a phone of 360 with text of 130 %, axe with the contrast rule on, targets of
// 44 px, and a picture of each to look at. In the folder of its area, so it has the words a doctor's page loads.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import ConsoleBookings from './index';
import { baby, doctorDay, onePatient, visit } from './samples';
import ConsoleBooking from './show';

const props = {
    auth: { user: { id: 'u', name: 'Rafiq Hasan' }, permissions: [] },
};

const pages: Record<string, { url: string; node: ReactElement }> = {
    'DC-bookings-day': {
        url: '/console/bookings?day=2027-01-17',
        node: <ConsoleBookings {...doctorDay([visit, baby])} />,
    },
    'DC-bookings-one': {
        url: '/console/bookings/b-1',
        node: <ConsoleBooking {...onePatient} />,
    },
};

/** Buttons, links and boxes of the page itself that are smaller than a finger. */
function tooSmall(): string[] {
    const targets = document.querySelectorAll<HTMLElement>(
        'main button, main a[href], main select, main input:not([type=radio])',
    );

    return [...targets]
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 0 && height < 43.5;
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
            `W12-${name}-${width}-${locale}-${theme}.png`,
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
            await shoot(`W12-${name}-360-${locale}-text130.png`, 360, 'wp-09');
        },
    );
});
