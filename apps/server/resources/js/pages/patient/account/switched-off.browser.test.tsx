// The pages of a deletion (plan-WP-08 decisions 33 and 51, CR-28) in a real browser: they fit a
// 360 px phone in Bangla with large text and in English, pass axe with real colours, and on the
// keep page "Keep my account" is the biggest button.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import {
    caregiversProps,
    dataRequest,
    dataRightsProps,
    familyProps,
    noRows,
} from '@/kit/test/account-pages';
import { correctionRequest } from '@/kit/test/accounts-admin';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import DataRequest from '@/pages/admin/data-rights/show';
import KeepAccount from '@/pages/patient/auth/keep-account';
import type {
    DataRightsPageProps,
    FamilyPageProps,
    KeepAccountPageProps,
} from '@/types/accounts-pages';
import type { DataRequestPageProps } from '@/types/admin-pages';
import Caregivers from './caregivers';
import DataRights from './data-rights';
import Family from './family';

const DAY = '2027-02-20T10:00:00+06:00';
const NAME = 'নুসরাত জাহান তাসনিম মীম';

const keep: KeepAccountPageProps = {
    eraseAfter: DAY,
    datePassed: false,
    consent: null,
    problem: null,
    actions: { submit: '/app/sign-in/gates/keep-account' },
};

const terms: KeepAccountPageProps = {
    ...keep,
    consent: {
        key: 'signup_required',
        version: 5,
        locale: 'bn',
        required: true,
        title: 'শর্ত, গোপনীয়তা ও রেকর্ডিং',
        body: ['আমরা আপনার রেকর্ড নিরাপদে রাখি।'],
        isDraft: false,
    },
};

const [me, child] = dataRightsProps.people;

const rights: DataRightsPageProps = {
    ...dataRightsProps,
    people:
        me && child
            ? [
                  { ...me, soleManagerOf: [NAME, 'Tuni'] },
                  { ...child, name: NAME },
              ]
            : [],
    deletionWaitDays: 60,
    requests: {
        ...noRows,
        data: [
            dataRequest({
                requestId: 'r7',
                person: { personId: 'p2', name: NAME },
                type: 'deletion',
                status: 'switched_off' as never,
                switchedOff: {
                    eraseAfter: DAY,
                    datePassed: false,
                    keepUrl: '/app/data-requests/r7/keep',
                },
            }),
        ],
    },
};

const family: FamilyPageProps = {
    ...familyProps,
    groups: familyProps.groups.map((group) => ({
        ...group,
        members: [
            {
                memberId: 'm1',
                personId: 'p2',
                name: NAME,
                role: 'dependant',
                relationship: 'daughter',
                joinedAt: '2026-11-05T09:00:00+06:00',
                isMe: false,
                notInUse: true,
                keep: { url: '/app/data-requests/r7/keep', until: DAY },
                consentNeeded: false,
                consentUrl: null,
                ownAccountOffered: false,
                url: null,
                removeUrl: null,
                makeHolderUrl: null,
            },
        ],
    })),
};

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
    { name: 'keep-account', element: <KeepAccount {...keep} /> },
    {
        name: 'keep-account, the date passed',
        element: <KeepAccount {...keep} datePassed />,
    },
    {
        name: 'keep-account, with the terms',
        element: <KeepAccount {...terms} />,
    },
    { name: 'data-rights', element: <DataRights {...rights} /> },
    { name: 'family', element: <Family {...family} /> },
    {
        name: 'caregivers',
        element: (
            <Caregivers
                {...caregiversProps}
                notInUseCaringFor={[
                    { linkId: 'l2', name: NAME, removeUrl: '/app/x' },
                ]}
            />
        ),
    },
    { name: 'staff, to accept', element: <DataRequest {...asked} /> },
    { name: 'staff, switched off', element: <DataRequest {...off} /> },
];

const props = { auth: { user: { id: 'u1', name: NAME }, permissions: [] } };

describe('the pages of a deletion on a small phone', () => {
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

    it.each([
        ['bn', 390],
        ['en', 1440],
    ] as const)(
        'on the keep page "Keep" is the biggest button, %s at %i px',
        async (locale, width) => {
            await page.viewport(width, 900);
            await renderKitPage(<KeepAccount {...keep} />, { locale });

            const [first, ...others] = [
                ...document.querySelectorAll<HTMLElement>('main button'),
            ].map((button) => button.getBoundingClientRect());

            expect(others.length).toBeGreaterThan(0);

            for (const other of others) {
                expect(first?.height).toBeGreaterThan(other.height);
                expect(first?.width).toBeGreaterThanOrEqual(other.width);
            }
        },
    );
});
