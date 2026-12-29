// DC-18, AD-14 and the duty tab of AD-12 in the real browser (plan-WP-11, group E1): nothing wider
// than a phone, axe with the contrast rule on, and a picture of each to look at.
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { night, rosterPage, shiftsPage } from '@/kit/doctors/roster-samples';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { AdminPage } from '@/kit/layouts/admin-page';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import DutyTab from '@/pages/admin/doctors/tabs/duty';
import ConsoleShifts from '@/pages/console/shifts/index';
import type { DoctorShowPageProps } from '@/types/doctors-pages';
import Roster from './index';

const pages = {
    'DC-18': {
        url: '/console/shifts',
        node: (
            <ConsoleShifts
                {...shiftsPage}
                consentDueUrl="/console/consent/doctor"
            />
        ),
    },
    'AD-14': {
        url: '/admin/roster',
        node: (
            <Roster
                {...rosterPage}
                leftOut={[
                    {
                        doctorName: 'Dr. Nadia Rahman',
                        startsAt: '2027-01-22T20:00:00+06:00',
                        reason: 'slot_clash',
                    },
                ]}
            />
        ),
    },
    'AD-12-duty': {
        url: '/admin/doctors/d-1?tab=duty',
        node: (
            <AdminPage title="Dr. Karim Uddin">
                <DutyTab
                    data={{
                        roles: ['DUT'],
                        rolesVersion: 'v1',
                        shifts: [{ shift: night, role: 'duty_doctor' }],
                        saveRoles: { url: '/x', stepUp: true },
                    }}
                    page={{} as DoctorShowPageProps}
                />
            </AdminPage>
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
        await renderKitPage(node, {
            theme,
            locale,
            url,
            props: {
                auth: {
                    user: { id: 'u', name: 'Dr. Karim Uddin' },
                    permissions: ['doctors.roster.manage'],
                },
            },
        });

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W11-${name}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });
});

describe('the forms of AD-14 on a phone', () => {
    it.each(['bn', 'en'] as const)(
        'a new shift: the calendar can be used inside the sheet (%s)',
        async (locale) => {
            await page.viewport(390, 900);
            await renderKitPage(<Roster {...rosterPage} />, {
                locale,
                url: '/admin/roster',
            });
            await userEvent.click(
                page.getByRole('button', {
                    name: w(locale, 'roster.action.new'),
                    exact: true,
                }),
            );
            await expect
                .element(page.getByRole('dialog').first())
                .toBeVisible();
            await expectNoAxeViolationsAll();
            await shoot(`W11-AD-14-new-390-${locale}.png`, 390, 'wp-09');
            await userEvent.click(
                page
                    .getByRole('button', {
                        name: w(locale, 'forms.date.open_calendar'),
                    })
                    .first(),
            );
            const cell = page
                .getByRole('cell')
                .getByText(locale === 'bn' ? '২১' : '21', { exact: true });
            await userEvent.click(cell.first());

            await expect
                .element(page.getByRole('textbox').first())
                .toHaveValue(locale === 'bn' ? '২১/০১/২০২৭' : '21/01/2027');
        },
    );
});

describe.each(['bn', 'en'] as const)(
    '360 wide with large text, %s',
    (locale) => {
        it.each(Object.entries(pages))('%s', async (_name, { url, node }) => {
            await renderNarrow(node, {
                locale,
                url,
                props: {
                    auth: {
                        user: { id: 'u', name: 'Dr. Karim Uddin' },
                        permissions: ['doctors.roster.manage'],
                    },
                },
            });
            await expectFitsNarrow();
        });
    },
);
