// The swap parts of DC-18 and AD-14 in the real browser (plan-WP-11, group E2): nothing wider than a
// phone, axe with the contrast rule on, and a picture of each to look at.
import { describe, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { rosterPage, shiftsPage } from '@/kit/doctors/roster-samples';
import {
    accepted,
    ask,
    asked,
    colleagues,
    givenUp,
    mine,
    waiting,
} from '@/kit/doctors/swap-samples';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import ConsoleShifts from '@/pages/console/shifts/index';
import Roster from './index';

const props = {
    auth: {
        user: { id: 'u', name: 'Dr. Karim Uddin' },
        permissions: ['doctors.roster.manage'],
    },
};

const pages = {
    'DC-18-swaps': {
        url: '/console/shifts',
        node: (
            <ConsoleShifts
                {...shiftsPage}
                supervised={[]}
                shifts={[
                    { ...mine, requestSwapUrl: null, swapRequest: asked },
                    {
                        ...mine,
                        shift: { ...mine.shift, id: 's-next' },
                        swapRequest: {
                            ...asked,
                            status: 'declined',
                            decidedReason: 'Nobody is free that night',
                            withdrawUrl: null,
                        },
                    },
                ]}
                swapAsks={[ask]}
                swapDecisions={[givenUp, waiting]}
            />
        ),
    },
    'AD-14-swaps': {
        url: '/admin/roster?tab=swap_requests',
        node: (
            <Roster
                {...rosterPage}
                tab="swap_requests"
                swapRequests={[givenUp, accepted, waiting]}
            />
        ),
    },
};

describe.each(Object.entries(pages))('%s', (name, { url, node }) => {
    it.each(
        combinations.flatMap((look) =>
            [390, 1440].map((width) => ({ ...look, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await renderKitPage(node, { theme, locale, url, props });

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W11-${name}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });
});

it.each(combinations)(
    'the form of a request on a phone, $theme, $locale',
    async ({ theme, locale }) => {
        await page.viewport(390, 844);
        await renderKitPage(
            <ConsoleShifts
                {...shiftsPage}
                supervised={[]}
                shifts={[mine]}
                colleagues={colleagues}
            />,
            { theme, locale, url: '/console/shifts', props },
        );
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'roster_swaps.my.ask'),
            }),
        );
        await userEvent.click(
            page.getByRole('radio', {
                name: w(locale, 'roster_swaps.kind.swap'),
            }),
        );

        expectFits(390);
        await expectNoAxeViolationsAll();
        await shoot(
            `W11-DC-18-swap-form-390-${locale}-${theme}.png`,
            390,
            'wp-09',
        );
    },
);

describe.each(['bn', 'en'] as const)(
    '360 wide with large text, %s',
    (locale) => {
        it.each(Object.entries(pages))('%s', async (_name, { url, node }) => {
            await renderNarrow(node, { locale, url, props });
            await expectFitsNarrow();
        });
    },
);
