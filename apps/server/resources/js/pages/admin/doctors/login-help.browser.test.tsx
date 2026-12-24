// AD-12, the help for a doctor who cannot sign in, in the real browser (plan-WP-11 decisions 4 and 50): the locked login with
// its dialog, and the look-up by number on the list. Nothing wider than the window, axe with the contrast rule on.
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { pageOf } from '@/kit/test/admin';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import type {
    DoctorShowPageProps,
    DoctorsIndexPageProps,
} from '@/types/doctors-pages';
import DoctorsIndex from './index';
import DoctorShow from './show';

const doctor: DoctorShowPageProps = {
    version: 'W/"1"',
    doctor: {
        name: 'Karim Uddin (Sample)',
        title: 'Dr.',
        bmdcNumber: 'SAMPLE-1042',
        status: 'approved',
        isHidden: false,
        isBookable: true,
        credentialsValidUntil: '2031-01-09',
        approvedAt: '2026-12-10T06:00:00Z',
        approvedBy: 'Sample Reviewer',
        isSample: true,
    },
    tabs: [],
    tab: null,
    profile: null,
    credentials: null,
    schedule: null,
    fees: null,
    duty: null,
    history: null,
    status: null,
    account: {
        signInPhoneMasked: '*******111',
        contactPhone: '+8801755555555',
        recovery: {
            phoneChangedAt: '2027-01-15T06:00:00Z',
            phoneChangedBy: 'Sample Admin',
            secondStepResetAt: null,
            secondStepResetBy: null,
        },
        lock: {
            since: '2027-01-15T06:20:00Z',
            version: 'W/"l1"',
            unlock: { url: '/admin/doctors/d-1/unlock', stepUp: true },
        },
        phoneVersion: 'W/"p1"',
        secondStepVersion: 'W/"s1"',
        changePhone: { url: '/admin/doctors/d-1/phone', stepUp: true },
        resetSecondStep: {
            url: '/admin/doctors/d-1/second-step/reset',
            stepUp: true,
        },
    },
    actions: { back: '/admin/doctors' },
};

const list: DoctorsIndexPageProps = {
    doctors: pageOf([]) as DoctorsIndexPageProps['doctors'],
    filters: { status: null, speciality: null, bookable: null, expiring: null },
    specialities: [],
    findByPhone: { url: '/admin/doctors/find', stepUp: false },
};

const props = {
    auth: {
        user: { id: 'u', name: 'Sample Admin' },
        permissions: ['foundation.roles.manage'],
    },
};

/** The button stands on the page, opens its dialog, and both fit. */
async function openAndLook(width: number, button: string, shot: string) {
    await expect
        .element(page.getByRole('button', { name: button }))
        .toBeVisible();
    expectFits(width);
    await expectNoAxeViolationsAll();
    await shoot(`${shot}-page.png`, width, 'wp-09');

    await page.getByRole('button', { name: button }).click();
    await expect.element(page.getByRole('alertdialog')).toBeVisible();
    expectFits(width);
    await expectNoAxeViolationsAll();
    await shoot(`${shot}-dialog.png`, width, 'wp-09');
}

describe.each([390, 1280])('help for a login, %i wide', (width) => {
    it.each(combinations)(
        'a locked login, $theme, $locale',
        async ({ theme, locale }) => {
            await page.viewport(width, 900);
            await renderKitPage(<DoctorShow {...doctor} />, {
                theme,
                locale,
                url: '/admin/doctors/d-1',
                props,
            });
            await openAndLook(
                width,
                w(locale, 'doctors_admin.account.unlock'),
                `W11-AD-12-locked-${width}-${locale}-${theme}`,
            );
        },
    );

    it.each(combinations)(
        'find by number, $theme, $locale',
        async ({ theme, locale }) => {
            await page.viewport(width, 900);
            await renderKitPage(<DoctorsIndex {...list} />, {
                theme,
                locale,
                url: '/admin/doctors',
                props,
            });
            await openAndLook(
                width,
                w(locale, 'doctors_admin.find.open'),
                `W11-AD-12-find-${width}-${locale}-${theme}`,
            );
        },
    );
});
