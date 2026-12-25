// AD-12, the card "account" in the real browser (plan-WP-11 decision 50): the page and the dialog of the number at the width
// of a phone and of a desk, in both languages and themes. Nothing wider than the window, axe with the contrast rule on.
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { like, w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import type { DoctorShowPageProps } from '@/types/doctors-pages';
import DoctorShow from '../show';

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
        lock: null,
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

describe.each([390, 1280])('AD-12, the card "account", %i wide', (width) => {
    it.each(combinations)('$theme, $locale', async ({ theme, locale }) => {
        const say = (key: string) => w(locale, `doctors_admin.account.${key}`);
        await page.viewport(width, 900);
        await renderKitPage(<DoctorShow {...doctor} />, {
            theme,
            locale,
            url: '/admin/doctors/d-1',
            props: {
                auth: {
                    user: { id: 'u', name: 'Sample Admin' },
                    permissions: ['foundation.roles.manage'],
                },
            },
        });
        await expect
            .element(
                page.getByText(locale === 'bn' ? '*******১১১' : '*******111'),
            )
            .toBeVisible();
        await expect
            .element(
                page.getByText(
                    locale === 'bn' ? '+৮৮০১৭৫৫৫৫৫৫৫৫' : '+8801755555555',
                ),
            )
            .toBeVisible();
        expectFits(width);
        // A button is as wide as its words, on a desk too.
        const change = page.getByRole('button', { name: say('phone.change') });
        expect(change.element().getBoundingClientRect().width).toBeLessThan(
            320,
        );
        await expectNoAxeViolationsAll();
        await shoot(
            `W11-AD-12-account-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );

        await userEvent.click(change);
        const dialog = page.getByRole('alertdialog');
        await userEvent.fill(
            dialog.getByRole('textbox', {
                name: like(locale, 'doctors_admin.account.phone.new_again'),
            }),
            '01922222222',
        );
        await expect.element(dialog.getByText('+880').first()).toBeVisible();
        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W11-AD-12-account-number-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });
});

it.each(['bn', 'en'] as const)(
    'AD-12, the card "account", 360 wide with large text, %s',
    async (locale) => {
        await renderNarrow(<DoctorShow {...doctor} />, { locale });
        await expectFitsNarrow();

        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'doctors_admin.account.phone.change'),
            }),
        );
        await expect.element(page.getByRole('alertdialog')).toBeVisible();
        await expectFitsNarrow();
    },
);
