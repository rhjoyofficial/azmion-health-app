// The doctor's own pages (plan-WP-11 group A) in a real browser: a phone and a desk, Bangla and
// English, Light and Night. Nothing may reach past the edge, and axe looks at the real colours.
// The files are A-<page>-<width>-<locale>-<theme>.png in node_modules/.cache/dorodi-evidence/wp-09/.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import {
    consentProps,
    credentialsProps,
    formProps,
    nidPictures,
    profileProps,
    statusProps,
} from '@/kit/test/doctor-own-fixtures';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import ApplicationForm from './application/form';
import ApplicationStatus from './application/status';
import DoctorConsent from './consent/doctor';
import Credentials from './credentials/index';
import EditProfile from './profile/edit';

const picture =
    'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"%3E%3Crect width="9" height="9" fill="%2388aabb"/%3E%3C/svg%3E';

const form = (
    <ApplicationForm
        {...formProps}
        status="changes_requested"
        reviewerMessage="Please send the back side of the National ID."
        photoUrl={picture}
        actions={{ ...formProps.actions, feeOffers: '/console/fee-offers' }}
    />
);

/** Shows one step of the form without the saves between: the steps are all in the page. */
function showStep(step: number) {
    const all = document.querySelector('div[hidden]')?.parentElement?.children;
    const steps = [...(all ?? [])].filter((box): box is HTMLElement =>
        Boolean(box.querySelector(':scope > section')),
    );
    expect(steps).toHaveLength(5);
    steps.forEach((box, index) => {
        box.hidden = index !== step - 1;
    });
}

const pages: [string, ReactElement, number?][] = [
    ['form-1-about', form, 1],
    ['form-2-degrees', form, 2],
    ['form-3-specialities', form, 3],
    ['form-4-documents', form, 4],
    ['form-5-send', form, 5],
    [
        'status-rejected',
        <ApplicationStatus
            key="status"
            {...statusProps}
            status="rejected"
            decidedAt="2027-01-16T06:00:00Z"
            rejectedReason="The certificate cannot be read."
            reapplyFrom="2027-02-15T06:00:00Z"
        />,
    ],
    [
        'credentials',
        <Credentials
            key="credentials"
            {...credentialsProps}
            credentials={[
                ...credentialsProps.credentials,
                { ...nidPictures, isDueSoon: false, canRenew: false },
            ]}
            consentDueUrl="/console/consent/doctor"
        />,
    ],
    ['consent', <DoctorConsent key="consent" {...consentProps} />],
    [
        'profile',
        <EditProfile
            key="profile"
            {...profileProps}
            live={{ ...profileProps.live, photoUrl: picture }}
            pending={{
                bioBn: 'হৃদরোগের চিকিৎসা করি।',
                bioEn: 'I treat heart disease.',
                photoUrl: picture,
                submittedAt: '2027-01-15T06:00:00Z',
            }}
        />,
    ],
];

describe.each(pages)('%s', (name, element, step) => {
    it.each(
        combinations.flatMap((mode) =>
            [390, 1440].map((width) => ({ ...mode, width })),
        ),
    )(
        'fits and has no axe violation: $width $locale $theme',
        async ({ width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(element, { locale, theme });

            if (step) {
                showStep(step);
            }

            await expectNoAxeViolationsAll(document.body);
            expectFits(width);
            await shoot(
                `A-${name}-${width}-${locale}-${theme}.png`,
                width,
                'wp-09',
            );
        },
    );
});

describe.each(['bn', 'en'] as const)(
    '360 wide with large text, %s',
    (locale) => {
        it.each(pages)('%s', async (_name, element, step) => {
            await renderNarrow(element, { locale });

            if (step) {
                showStep(step);
            }

            await expectFitsNarrow();
        });
    },
);
