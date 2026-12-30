// The call page of the patient in a real browser (plan-WP-16, beside the call): the chat, the papers and the invitations on a small cheap
// phone, 360 px wide, in Bangla and English. Nothing reaches past the right edge, what is pressed is at least 44 px high, axe runs with the
// contrast rule on real colours. The room itself needs two browsers and a call server: tests/site/call-journeys.mjs.
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { besideServer } from '@/kit/call/beside-samples';
import { patientPage, waitingState } from '@/kit/call/samples';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { tooSmall } from '@/kit/test/browser-touch';
import { w } from '@/kit/test/lang-words';
import type { Locale } from '@/types/ui-kit';
import PatientCall from './call';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
// The live line needs a server.
vi.mock('@/kit/call/live', () => ({ default: () => null }));

const props = {
    auth: { user: { id: 'u1', name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরী' } },
};
const url = '/app/people/p1/consults/c1/call';

async function open(
    locale: Locale,
    look: { theme?: 'light' | 'dark'; largeText?: boolean } = {},
) {
    await renderKitPage(
        <PatientCall
            {...patientPage}
            urls={{ ...patientPage.urls, invitations: `${url}/invitations` }}
        />,
        { ...look, locale, url, props },
    );
    // All three have their answer: the lines, the papers and the numbers.
    await expect
        .element(page.getByText('Paracetamol/Caffeine', { exact: false }))
        .toBeInTheDocument();
    await expect
        .element(page.getByText('Blood_report', { exact: false }))
        .toBeInTheDocument();
    await expect
        .element(page.getByText('678', { exact: false }))
        .toBeInTheDocument();
}

beforeEach(() => {
    const answer = besideServer(waitingState);
    requestJson.mockReset();
    requestJson.mockImplementation(
        async (address: string, options?: { method?: string }) =>
            answer(address, options),
    );
});

describe('beside the call of the patient', () => {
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
            `W16-beside-patient-${width}-${locale}-${theme}.png`,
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
            await shoot(
                `W16-beside-patient-360-${locale}-text130.png`,
                360,
                'wp-09',
            );
        },
    );

    it.each(['bn', 'en'] as const)(
        'a line is written with the keyboard and stands in sight at the end, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await open(locale);
            await userEvent.fill(
                page.getByRole('textbox', {
                    name: w(locale, 'call.chat.field'),
                }),
                'জি, বুঝেছি',
            );
            await userEvent.keyboard('{Tab}{Enter}');

            const list = page.getByRole('log').element();
            await expect
                .poll(() => list.textContent?.includes('জি, বুঝেছি'))
                .toBe(true);
            // The newest line is in the part of the list that shows.
            await expect
                .poll(
                    () =>
                        list.scrollHeight - list.scrollTop - list.clientHeight,
                )
                .toBeLessThan(2);
            expect(
                (
                    page
                        .getByRole('textbox', {
                            name: w(locale, 'call.chat.field'),
                        })
                        .element() as HTMLTextAreaElement
                ).value,
            ).toBe('');
            expectFits(360);
        },
    );
});
