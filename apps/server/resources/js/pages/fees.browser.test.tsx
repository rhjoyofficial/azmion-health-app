// The pages about fees and specialities in a real browser (plan-WP-11 group C): bn and en, Light and
// Night, at 390 and 1440. Each look fits its width and passes every axe rule, contrast included; a
// picture of each is written for the eyes.
import { screen } from '@testing-library/react';
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { AdminPage } from '@/kit/layouts/admin-page';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import {
    expectNoAxeViolationsAll,
    kitCommands,
} from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import {
    doctorPage,
    feesTab,
    ownOffers,
    specialitiesPage,
} from '@/kit/test/fee-fixtures';
import { like, w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import FeesTab from '@/pages/admin/doctors/tabs/fees';
import Specialities from '@/pages/admin/specialities/index';
import FeeOffers from '@/pages/console/fee-offers/index';

async function shot(name: string, width: number, isWholePage = true) {
    const height = isWholePage
        ? Math.max(844, document.documentElement.scrollHeight)
        : 900;
    await page.viewport(width, height);
    const png = await page.screenshot({ base64: true, save: false });
    await kitCommands.writeEvidence(`${name}-${width}.png`, png, 'base64');
}

const list = (
    <Specialities catalogue={specialitiesPage.catalogue} fees={null} />
);
const grids = <Specialities catalogue={null} fees={specialitiesPage.fees} />;
const own = (
    <FeeOffers {...ownOffers} consentDueUrl="/console/consent/doctor" />
);

const screens: [string, ReactElement, string][] = [
    ['AD-13-list', list, '/admin/specialities'],
    ['AD-13-fees', grids, '/admin/specialities'],
    [
        'AD-12-fees',
        <AdminPage key="tab" title="Dr. Karim Uddin">
            <FeesTab data={feesTab} page={doctorPage()} />
        </AdminPage>,
        '/admin/doctors/d-1',
    ],
    ['DC-fee-offers', own, '/console/fee-offers'],
];

describe.each(combinations)('$theme, $locale', (combo) => {
    const props = {
        auth: { user: { id: 'u1', name: 'Morium Khatun' }, permissions: [] },
    };
    const look = `${combo.locale}${combo.theme === 'dark' ? '-night' : ''}`;

    it.each(screens)('%s at 390 and 1440', async (name, element, url) => {
        for (const width of [390, 1440]) {
            await page.viewport(width, 900);
            const view = await renderKitPage(element, { ...combo, url, props });
            expectFits(width);
            await expectNoAxeViolationsAll();
            await shot(`${name}-${look}`, width);
            view.unmount();
        }
    });

    it('the form of a fee, of a speciality and the question before a yes, at 390', async () => {
        const open = async (
            name: string,
            element: ReactElement,
            button: string | RegExp,
        ) => {
            await page.viewport(390, 900);
            const view = await renderKitPage(element, {
                ...combo,
                url: '/admin/specialities',
                props,
            });
            await userEvent.click(
                screen.getAllByRole('button', { name: button })[0],
            );
            await expect
                .poll(
                    () =>
                        screen.queryByRole('dialog') ??
                        screen.queryByRole('alertdialog'),
                )
                .not.toBeNull();
            // The sheet slides in; axe reads the colours once it stands still.
            await Promise.all(
                document.getAnimations().map((motion) => motion.finished),
            );
            expectFits(390);
            await expectNoAxeViolationsAll();
            await shot(`${name}-${look}`, 390, false);
            view.unmount();
        };
        const heart = specialitiesPage.fees?.grids[0].name[combo.locale] ?? '';

        await open(
            'AD-13-set-fee',
            grids,
            w(combo.locale, 'fees.set_of', { name: heart }),
        );
        await open(
            'AD-13-edit',
            list,
            w(combo.locale, 'fees.entry.edit_of', { name: heart }),
        );
        await open(
            'DC-accept',
            own,
            like(combo.locale, 'fees.offers.accept_now'),
        );
    });
});

describe.each(['bn', 'en'] as const)(
    '360 wide with large text, %s',
    (locale) => {
        it.each(screens)('%s', async (_name, element, url) => {
            await renderNarrow(element, { locale, url });
            await expectFitsNarrow();
        });
    },
);
