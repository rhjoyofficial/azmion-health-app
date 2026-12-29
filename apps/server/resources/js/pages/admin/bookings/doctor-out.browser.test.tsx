// "The doctor cannot come" (plan-WP-19, DC-21, PA-37, WB-32) in the real browser: the pages of the doctor, of the office and of the
// patient, every state in light and dark, Bangla and English, on a phone of 360 and on 1440, with axe and its contrast rule on.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import ConsoleCannotCome from '@/pages/console/bookings/cannot-come';
import ConsoleBookings from '@/pages/console/bookings/index';
import {
    cannotCome,
    closedFor,
    doctorDay,
    nobodyFree,
    passed,
    visit,
    waiting,
} from '@/pages/console/bookings/samples';
import {
    given,
    movedByDoctor,
    offered,
    own,
    show,
} from '@/pages/patient/booking/mine-fixtures';
import NewDoctor from '@/pages/patient/booking/new-doctor';
import BookingShow from '@/pages/patient/booking/show';
import AdminCannotCome from './cannot-come';
import { onePage } from './samples';
import OfficeBooking from './show';

const props = {
    auth: { user: { id: 'u', name: 'Rafiq Hasan' }, permissions: [] },
};
const CONSOLE = '/console/bookings/b-1/pass-doctors';
const PATIENT = '/app/people/p1/bookings/b1/new-doctor';

const pages: Record<string, { url: string; node: ReactElement }> = {
    'DC-21-pass': { url: CONSOLE, node: <ConsoleCannotCome {...cannotCome} /> },
    'DC-21-waits': { url: CONSOLE, node: <ConsoleCannotCome {...waiting} /> },
    'DC-21-nobody': {
        url: CONSOLE,
        node: <ConsoleCannotCome {...nobodyFree} />,
    },
    'DC-21-closed': {
        url: CONSOLE,
        node: <ConsoleCannotCome {...closedFor('by_the_hour')} />,
    },
    'DC-21-list': {
        url: '/console/bookings',
        node: <ConsoleBookings {...doctorDay([visit, passed])} />,
    },
    'AD-15-cannot-come': {
        url: '/admin/bookings/b-2/pass-doctors',
        node: (
            <AdminCannotCome {...cannotCome} doctor={waiting.offer!.doctor} />
        ),
    },
    'AD-15-doctor-out': {
        url: '/admin/bookings/b-2',
        node: (
            <OfficeBooking
                {...onePage}
                cannotComeUrl="/admin/bookings/b-2/pass-doctors"
            />
        ),
    },
    'PA-37-offer': { url: PATIENT, node: <NewDoctor {...offered} /> },
    'PA-37-no-due': {
        url: PATIENT,
        node: (
            <NewDoctor
                {...offered}
                offer={{ ...offered.offer!, dueAllowed: false }}
            />
        ),
    },
    'PA-37-over': {
        url: PATIENT,
        node: (
            <NewDoctor
                {...offered}
                offer={{ ...offered.offer!, until: offered.offer!.serverNow }}
            />
        ),
    },
    'PA-37-given': { url: PATIENT, node: <NewDoctor {...given} /> },
    'PA-37-time': { url: PATIENT, node: <NewDoctor {...movedByDoctor} /> },
    'PA-22-offer': {
        url: '/app/people/p1/bookings/b1',
        node: (
            <BookingShow
                {...show}
                own={{ ...own, doctorActed: { kind: 'offer', url: PATIENT } }}
            />
        ),
    },
};

/** What can be pressed in the page and is lower than a finger. A radio button of the kit is measured with its row. */
function tooSmall(): string[] {
    return [
        ...document.querySelectorAll<HTMLElement>(
            'main button, main a[href], main select, main textarea',
        ),
    ]
        .map((one) =>
            ['radio', 'checkbox'].includes(one.getAttribute('role') ?? '')
                ? (one.parentElement ?? one)
                : one,
        )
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
            `W19-${name}-${width}-${locale}-${theme}.png`,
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

it.each(combinations)(
    'the windows of a no and of a cancel on a phone, $theme, $locale',
    async ({ theme, locale }) => {
        await page.viewport(360, 800);
        for (const [node, key] of [
            [<NewDoctor key="offer" {...offered} />, 'no'],
            [<NewDoctor key="given" {...given} />, 'cancel'],
        ] as const) {
            const view = await renderKitPage(node, {
                theme,
                locale,
                url: PATIENT,
                props,
            });
            await userEvent.click(
                page.getByRole('button', {
                    name: w(locale, `booking_new_doctor.${key}`),
                }),
            );

            await expect
                .element(page.getByRole('alertdialog'))
                .toBeInTheDocument();
            expectFits(360);
            await expectNoAxeViolationsAll();
            view.unmount();
        }
    },
);
