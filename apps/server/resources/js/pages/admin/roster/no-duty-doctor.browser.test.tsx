// AD-14 and DC-18 in the real browser: a published shift without a duty doctor, and the question before
// the last one is taken off. Nothing wider than a phone, axe with the contrast rule on, a picture each.
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { rosterPage, shiftsPage } from '@/kit/doctors/roster-samples';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import ConsoleShifts from '@/pages/console/shifts/index';
import Roster from './index';

const [published] = rosterPage.shifts;
const [supervised] = shiftsPage.supervised;
const pages = {
    'DC-18': {
        url: '/console/shifts',
        full: <ConsoleShifts {...shiftsPage} />,
        empty: (
            <ConsoleShifts
                {...shiftsPage}
                supervised={[{ ...supervised, seats: [supervised.seats[0]] }]}
            />
        ),
    },
    'AD-14': {
        url: '/admin/roster',
        full: <Roster {...rosterPage} shifts={[published]} />,
        empty: (
            <Roster
                {...rosterPage}
                shifts={[{ ...published, seats: [published.seats[0]] }]}
            />
        ),
    },
};

describe.each(Object.entries(pages))('%s', (name, { url, full, empty }) => {
    it.each(combinations)('$theme, $locale', async ({ theme, locale }) => {
        const options = {
            theme,
            locale,
            url,
            props: {
                auth: {
                    user: { id: 'u', name: 'Dr. Karim Uddin' },
                    permissions: ['doctors.roster.manage'],
                },
            },
        };
        await page.viewport(390, 900);
        await renderKitPage(empty, options);
        await expect
            .element(page.getByText(w(locale, 'roster.seats.no_duty_doctor')))
            .toBeVisible();
        expectFits(390);
        await expectNoAxeViolationsAll();
        await shoot(
            `W11-${name}-no-duty-doctor-390-${locale}-${theme}.png`,
            390,
            'wp-09',
        );
    });

    it.each(combinations)(
        'the question, $theme, $locale',
        async ({ theme, locale }) => {
            await page.viewport(390, 900);
            await renderKitPage(full, { theme, locale, url });
            await userEvent.click(
                page.getByRole('button', {
                    name: w(locale, 'roster.action.remove_of', {
                        name: 'Dr. Nadia Rahman',
                    }),
                }),
            );
            await expect
                .element(
                    page.getByText(w(locale, 'roster.confirm.remove.last')),
                )
                .toBeVisible();
            await expectNoAxeViolationsAll();
            await shoot(
                `W11-${name}-last-off-390-${locale}-${theme}.png`,
                390,
                'wp-09',
            );
        },
    );
});
