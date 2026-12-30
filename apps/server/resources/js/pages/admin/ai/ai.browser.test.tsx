// The office page of the AI in the real browser (plan-WP-20): nothing wider than a phone of 360, also with
// text of 130 %, axe with the contrast rule on, targets of 44 px, and a picture of each to look at.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import AiOffice from './index';
import { aiOffice } from './samples';

const url = '/admin/ai';
const props = {
    auth: { user: { id: 'u', name: 'Rafiq Hasan' }, permissions: [] },
};

const pages: Record<string, ReactElement> = {
    'AI-office': <AiOffice {...aiOffice} />,
    'AI-office-away': (
        <AiOffice
            {...aiOffice}
            usage={[]}
            state={{
                ...aiOffice.state!,
                isThere: false,
                mayAnswer: false,
                stopped: ['doctor.brief'],
            }}
        />
    ),
};

/** Buttons and links of the page itself that are lower than a finger. */
const tooSmall = () =>
    [...document.querySelectorAll<HTMLElement>('main button, main a[href]')]
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 0 && height < 43.5;
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);

describe.each(Object.entries(pages))('%s', (name, node) => {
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
            `W20-${name}-${width}-${locale}-${theme}.png`,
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
        },
    );
});
