// The call page of the doctor in a real browser (plan-WP-16, beside the call): the chat and the papers of the patient, 360 px wide as on a
// phone and wide as on a desk, in Bangla and English, light and dark.
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { besideServer } from '@/kit/call/beside-samples';
import { doctorPage } from '@/kit/call/samples';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { tooSmall } from '@/kit/test/browser-touch';
import type { Locale } from '@/types/ui-kit';
import DoctorCall from './call';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
// The live line needs a server.
vi.mock('@/kit/call/live', () => ({ default: () => null }));

const props = {
    auth: {
        user: { id: 'd1', name: 'Dr. Farhana Haque' },
        permissions: [],
    },
};

async function open(
    locale: Locale,
    look: { theme?: 'light' | 'dark'; largeText?: boolean } = {},
) {
    await renderKitPage(<DoctorCall {...doctorPage} />, {
        ...look,
        locale,
        url: '/console/consults/c1/call',
        props,
    });
    await expect
        .element(page.getByText('Paracetamol/Caffeine', { exact: false }))
        .toBeInTheDocument();
    await expect
        .element(page.getByText('Blood_report', { exact: false }))
        .toBeInTheDocument();
}

beforeEach(() => {
    const answer = besideServer(doctorPage.state);
    requestJson.mockReset();
    requestJson.mockImplementation(
        async (address: string, options?: { method?: string }) =>
            answer(address, options),
    );
});

describe('beside the call of the doctor', () => {
    it.each(
        combinations.flatMap((look) =>
            [360, 1440].map((width) => ({ ...look, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await open(locale, { theme });

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W16-beside-doctor-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        '%s: fits 360 with large text (130), targets for a finger',
        async (locale) => {
            await page.viewport(360, 800);
            await open(locale, { largeText: true });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );
});
