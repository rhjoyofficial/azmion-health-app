// AD-12, the list of doctors in the real browser (plan-WP-11): every state and mark a row can have, the longest name without
// a space, the filters, on a desk and on phones. Light and Night at 1440 and 390, large text at 360.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { adminShared, pageOf } from '@/kit/test/admin-fixtures';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { like, w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import type { DoctorRow, DoctorsIndexPageProps } from '@/types/doctors-pages';
import type { Locale } from '@/types/ui-kit';
import DoctorsIndex from './index';

const GP = { bn: 'সাধারণ চিকিৎসা', en: 'General practice' };
const HEART = { bn: 'হৃদরোগ', en: 'Cardiology' };

const plain: DoctorRow = {
    name: 'Nadia Rahman',
    title: 'Dr.',
    bmdcNumber: 'SAMPLE-1042',
    specialities: [GP, HEART],
    status: 'approved',
    isHidden: false,
    isBookable: true,
    credentialsValidUntil: '2031-01-09',
    hasRenewalWaiting: false,
    isDocumentMissing: false,
    isSample: false,
    showUrl: '/admin/doctors/d-1',
};
const marked: DoctorRow = {
    ...plain,
    name: 'Averyveryveryveryveryverylongnamewithoutanyspaceatall Chowdhury',
    title: 'Associate Professor Dr.',
    status: 'suspended',
    isHidden: true,
    isBookable: false,
    hasRenewalWaiting: true,
    isDocumentMissing: true,
    isSample: true,
    showUrl: '/admin/doctors/d-2',
};
const gone: DoctorRow = {
    ...plain,
    name: 'মোহাম্মদ আব্দুল্লাহ আল মামুন চৌধুরী',
    title: null,
    specialities: [],
    status: 'left',
    isBookable: false,
    credentialsValidUntil: null,
    showUrl: '/admin/doctors/d-3',
};
const props: DoctorsIndexPageProps = {
    doctors: pageOf([plain, marked, gone], {
        total: 45,
    }) as DoctorsIndexPageProps['doctors'],
    filters: { status: null, speciality: null, bookable: null, expiring: null },
    specialities: [
        { id: 's-1', name: GP },
        { id: 's-2', name: HEART },
    ],
    findByPhone: null,
};
const none: DoctorsIndexPageProps = {
    ...props,
    doctors: pageOf([]) as unknown as DoctorsIndexPageProps['doctors'],
};
// A vi.fn() of the test setup: no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
const look = { url: '/admin/doctors', props: adminShared('ADM') };

/** Every doctor of the page is there with what a reader needs: name, state, the way in. */
function expectRows(locale: Locale) {
    for (const row of [plain, marked, gone]) {
        const name = [row.title, row.name].filter(Boolean).join(' ');
        const link = screen
            .getAllByRole('link', { name })
            .find((one) => one.getBoundingClientRect().height > 0);
        expect(link).toHaveAttribute('href', row.showUrl);
        const state = w(locale, `doctors_common.status.${row.status}`);
        expect(
            screen
                .getAllByText(state)
                .some((one) => one.getBoundingClientRect().height > 0),
        ).toBe(true);
    }
}

describe.each([1440, 390])('at %i wide', (width) => {
    it.each(combinations)('$theme, $locale', async ({ theme, locale }) => {
        await page.viewport(width, 900);
        await renderKitPage(<DoctorsIndex {...props} />, {
            ...look,
            theme,
            locale,
        });

        expectRows(locale);
        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W11-AD-12-list-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });
});

describe.each(['bn', 'en'] as const)(
    '360 wide with large text, %s',
    (locale) => {
        it('the list', async () => {
            await renderNarrow(<DoctorsIndex {...props} />, {
                ...look,
                locale,
            });
            expectRows(locale);
            await expectFitsNarrow();
        });

        it('a filter is chosen by hand and goes into the address', async () => {
            await renderNarrow(<DoctorsIndex {...props} />, {
                ...look,
                locale,
            });
            await userEvent.selectOptions(
                page.getByLabelText(
                    like(locale, 'doctors_common.filter.status'),
                ),
                'suspended',
            );

            expect(get.mock.calls.at(-1)?.slice(0, 2)).toEqual([
                '/admin/doctors',
                { filter: { status: 'suspended' } },
            ]);
        });

        it('nobody found', async () => {
            await renderNarrow(<DoctorsIndex {...none} />, { ...look, locale });
            expect(
                screen.getAllByText(
                    w(locale, 'doctors_common.list.empty.title'),
                ),
            ).not.toHaveLength(0);
            await expectFitsNarrow();
        });
    },
);
