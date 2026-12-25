// The staff page of a deletion (plan-WP-08 decisions 33 and 51, CR-28) in a real browser: it fits a 360 px
// phone in Bangla with large text and in English, and passes axe with real colours. It stands here and not with
// the pages of the patient, so that it is tested with the words the staff load.
import type { ReactElement } from 'react';
import { describe, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { correctionRequest } from '@/kit/test/accounts-admin';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import type { DataRequestPageProps } from '@/types/admin-pages';
import DataRequest from './show';

const DAY = '2027-02-20T10:00:00+06:00';
const NAME = 'নুসরাত জাহান তাসনিম মীম';

const asked: DataRequestPageProps = {
    ...correctionRequest,
    correction: null,
    request: {
        ...correctionRequest.request,
        requestId: '019b3f6e-0000-7000-8000-0000000091ad',
        type: 'deletion',
        origin: 'operations',
        details: null,
    },
    actions: {
        ...correctionRequest.actions,
        acceptDeletion: '/admin/data-requests/r1/accept-deletion',
        undoAccept: null,
    },
};

const off: DataRequestPageProps = {
    ...asked,
    request: {
        ...asked.request,
        status: 'switched_off' as never,
        switchedOff: {
            acceptedAt: '2026-12-22T10:00:00+06:00',
            eraseAfter: DAY,
            lastNoticeAt: null,
            stopped: {
                at: '2027-02-20T11:00:00+06:00',
                reason: 'A legal hold is on this person. Nothing can be deleted until it is released.',
            },
        },
    },
    nextStatuses: [],
    actions: {
        ...asked.actions,
        update: null,
        assignToMe: null,
        acceptDeletion: null,
        undoAccept: '/admin/data-requests/r1/undo-accept',
    },
};

const pages: { name: string; element: ReactElement }[] = [
    { name: 'to accept', element: <DataRequest {...asked} /> },
    { name: 'switched off', element: <DataRequest {...off} /> },
];

const props = { auth: { user: { id: 'u1', name: NAME }, permissions: [] } };

describe('the staff page of a deletion on a small phone', () => {
    it.each(pages)(
        '$name fits 360 px in Bangla with large text and in English',
        async ({ element }) => {
            await page.viewport(360, 800);

            const bangla = await renderKitPage(element, {
                locale: 'bn',
                largeText: true,
                props,
            });

            expectFits(360);
            bangla.unmount();

            await renderKitPage(element, { locale: 'en', props });
            expectFits(360);
        },
    );

    it.each(pages)(
        '$name passes axe with real colours: Bangla in Night, English in Light',
        async ({ element }) => {
            await page.viewport(360, 800);

            const night = await renderKitPage(element, {
                locale: 'bn',
                theme: 'dark',
                props,
            });

            await expectNoAxeViolationsAll();
            night.unmount();

            await renderKitPage(element, { locale: 'en', props });
            await expectNoAxeViolationsAll();
        },
    );
});
