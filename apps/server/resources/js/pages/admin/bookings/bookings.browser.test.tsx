// The pages of the office (AD-15) and of the doctor in the real browser (plan-WP-12, group D): nothing
// wider than a phone of 360 with text of 130 %, axe with the contrast rule on, targets of 44 px, and a
// picture of each to look at.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import ConsoleBookings from '@/pages/console/bookings/index';
import {
    baby,
    doctorDay,
    onePatient,
    visit,
} from '@/pages/console/bookings/samples';
import ConsoleBooking from '@/pages/console/bookings/show';
import OfficeBookings from './index';
import { called, masked, missed, officeList, onePage, toCall } from './samples';
import OfficeBooking from './show';

const props = {
    auth: { user: { id: 'u', name: 'Rafiq Hasan' }, permissions: [] },
};

const pages: Record<string, { url: string; node: ReactElement }> = {
    'AD-15-day': {
        url: '/admin/bookings?filter[day]=2027-01-17',
        node: (
            <OfficeBookings
                {...officeList([masked, called], '/admin/bookings?cursor=c2')}
            />
        ),
    },
    'AD-15-calls': {
        url: '/admin/bookings?filter[doctor_out]=1',
        node: <OfficeBookings {...officeList([toCall, called])} />,
    },
    'AD-15-one': {
        url: '/admin/bookings/b-2',
        node: <OfficeBooking {...onePage} />,
    },
    'AD-15-no-show': {
        url: '/admin/bookings/b-2',
        node: <OfficeBooking {...missed} />,
    },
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

it.each(combinations)(
    'the cancel of the office on a phone, $theme, $locale',
    async ({ theme, locale }) => {
        await page.viewport(360, 800);
        await renderKitPage(<OfficeBooking {...onePage} />, {
            theme,
            locale,
            url: '/admin/bookings/b-2',
            props,
        });
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'booking_office.cancel.open'),
            }),
        );

        await expect.element(page.getByRole('alertdialog')).toBeInTheDocument();
        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(
            `W12-AD-15-cancel-360-${locale}-${theme}.png`,
            360,
            'wp-09',
        );
    },
);

it.each(combinations)(
    'the window that puts a no-show right on a phone, $theme, $locale',
    async ({ theme, locale }) => {
        await page.viewport(360, 800);
        await renderKitPage(<OfficeBooking {...missed} />, {
            theme,
            locale,
            url: '/admin/bookings/b-2',
            props,
        });
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'booking_office.no_show.open'),
            }),
        );
        await userEvent.fill(
            page.getByRole('textbox', {
                // The mark of a required field belongs to its name.
                name: w(locale, 'booking_office.no_show.share'),
                exact: false,
            }),
            '50',
        );

        await expect.element(page.getByRole('alertdialog')).toBeInTheDocument();
        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(
            `W12-AD-15-no-show-window-360-${locale}-${theme}.png`,
            360,
            'wp-09',
        );
    },
);
