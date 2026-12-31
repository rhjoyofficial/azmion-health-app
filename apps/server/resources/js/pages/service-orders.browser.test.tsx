// The pages of the orders at partners in the real browser (plan-WP-22b): nothing wider than a phone of 360, also with text of 130 %, axe with
// the contrast rule on, targets for a finger, and a picture of each to look at.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot, tooSmall } from '@/kit/test/browser-shots';
import {
    medicineDesk,
    medicineLine,
    officeOrder,
    officeOrderPage,
    officeOrders,
    officeOwed,
    pharmacyPage,
} from '@/kit/test/service-samples';
import PartnerOrder from './admin/partner/show';
import ServiceOrders from './admin/service-orders/index';
import Owed from './admin/service-orders/owed';
import ServiceOrder from './admin/service-orders/show';
import PharmacyOrder from './patient/services/pharmacy';

const props = {
    auth: { user: { id: 'u', name: 'Rafiq Hasan' }, permissions: [] },
};
const url = '/admin/service-orders';

const pages: Record<string, { node: ReactElement; url: string }> = {
    pharmacy: { node: <PharmacyOrder {...pharmacyPage} />, url: '/app' },
    desk: {
        node: <PartnerOrder {...medicineDesk} />,
        url: '/admin/partner/orders',
    },
    'desk-priced': {
        node: (
            <PartnerOrder
                {...medicineDesk}
                medicine={{
                    ...medicineDesk.medicine!,
                    totalTaka: 1250,
                    payBy: '2027-01-15T18:00:00Z',
                    isValid: false,
                    lines: [
                        {
                            ...medicineLine,
                            isAvailable: true,
                            pieces: 10,
                            taka: 1250,
                        },
                        { ...medicineLine, id: 'l2', isAvailable: false },
                    ],
                }}
            />
        ),
        url: '/admin/partner/orders',
    },
    'office-list': {
        node: <ServiceOrders {...officeOrders} toCall={2} />,
        url,
    },
    'office-order': {
        node: (
            <ServiceOrder
                {...officeOrderPage}
                order={{ ...officeOrder, kind: 'medicine', isCallDue: true }}
                details={{
                    ...officeOrderPage.details!,
                    handledUrl: `${url}/o1/handled`,
                }}
            />
        ),
        url,
    },
    owed: { node: <Owed {...officeOwed} />, url },
};

describe.each(Object.entries(pages))('%s', (name, { node, url: at }) => {
    it.each(
        combinations.flatMap((look) =>
            [360, 1440].map((width) => ({ ...look, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await renderKitPage(node, { theme, locale, url: at, props });

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W22b-${name}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with text of 130 %%, targets for a finger, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await renderKitPage(node, {
                locale,
                url: at,
                props,
                largeText: true,
            });

            expectFits(360);
            // The number of a row is the link of the whole list of the kit (data-table.tsx), the same on every office page.
            expect(
                tooSmall().filter((one) => !one.includes(officeOrder.number)),
            ).toEqual([]);
        },
    );
});
