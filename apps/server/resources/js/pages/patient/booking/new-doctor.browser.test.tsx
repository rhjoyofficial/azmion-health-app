// PA-37 and WB-32 (plan-WP-19 decisions 16 to 19) in the real browser: the offer of a dearer doctor, another doctor at once, another time,
// every look, and the two windows that ask once more.
import { expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { everyLook, viewer } from '@/kit/test/every-look';
import { w } from '@/kit/test/lang-words';
import {
    doctorOut,
    given,
    movedByDoctor,
    offerChecked,
    offered,
} from './mine-fixtures';
import NewDoctor from './new-doctor';
import BookingShow from './show';

const PATIENT = '/app/people/p1/bookings/b1/new-doctor';

everyLook({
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
    'PA-37-checked': { url: PATIENT, node: <NewDoctor {...offerChecked} /> },
    'PA-37-given': { url: PATIENT, node: <NewDoctor {...given} /> },
    'PA-37-time': { url: PATIENT, node: <NewDoctor {...movedByDoctor} /> },
    'PA-22-offer': {
        url: '/app/people/p1/bookings/b1',
        node: (
            <BookingShow
                {...doctorOut}
                own={{
                    ...doctorOut.own!,
                    doctorActed: { kind: 'offer', url: PATIENT },
                }}
            />
        ),
    },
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
                props: viewer,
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
