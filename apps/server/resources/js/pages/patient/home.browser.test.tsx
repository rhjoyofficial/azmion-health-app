// The home of a patient in a real browser (PA-15, WP-26): a small phone with large text, both languages, light and dark, low data.
import { describe, expect, it, vi } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot, tooSmall } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import PatientHome from './home';
import { emptyHome, fullHome, waitingHome } from './home-fixtures';

// The live line needs a server.
vi.mock('@/kit/queue/live', () => ({ LiveBooking: () => null }));

const lost = { isRead: false, data: null };
const props = {
    auth: { user: { id: 'u1', name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরী' } },
};
const shots = [
    { name: 'empty', home: emptyHome },
    { name: 'full', home: fullHome },
    { name: 'waiting', home: waitingHome },
    {
        name: 'lost',
        home: {
            ...fullHome,
            next: lost,
            doctor: lost,
            waits: lost,
            ways: lost,
        },
    },
];

describe('the home of a patient on a small phone', () => {
    it.each(
        shots.flatMap((shot) =>
            (['bn', 'en'] as const).map((locale) => ({ ...shot, locale })),
        ),
    )(
        '$name, $locale: fits 360 px with large text (130 %)',
        async ({ home, locale }) => {
            await page.viewport(360, 800);
            await renderKitPage(<PatientHome {...home} />, {
                locale,
                largeText: true,
                props,
            });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );

    it.each(['bn', 'en'] as const)(
        '%s: 999 and the danger signs stand in the first look at the page, also with large text',
        async (locale) => {
            await page.viewport(360, 640);
            await renderKitPage(<PatientHome {...fullHome} />, {
                locale,
                largeText: true,
                props,
            });

            for (const word of ['call', 'help']) {
                const box = page
                    .getByRole('main')
                    .getByRole('link', {
                        name: w(locale, `booking_find.danger_line.${word}`),
                    })
                    .element()
                    .getBoundingClientRect();
                expect(box.top, word).toBeGreaterThan(0);
                expect(box.bottom, word).toBeLessThanOrEqual(640);
            }
        },
    );

    it.each(shots)(
        '$name passes axe with real colours: Bangla in Night, English in Light',
        async ({ home }) => {
            await page.viewport(360, 800);
            const night = await renderKitPage(<PatientHome {...home} />, {
                locale: 'bn',
                theme: 'dark',
                props,
            });
            await expectNoAxeViolationsAll();
            night.unmount();

            await renderKitPage(<PatientHome {...home} />, {
                locale: 'en',
                props,
            });
            expectFits(360);
            await expectNoAxeViolationsAll();
        },
    );

    it('loads no picture at all, so low data has nothing to save', async () => {
        await page.viewport(360, 800);
        await renderKitPage(<PatientHome {...fullHome} />, {
            locale: 'bn',
            props: {
                ...props,
                prefs: {
                    locale: 'bn',
                    locales: ['bn', 'en'],
                    digits: 'bangla',
                    number_grouping: 'lakh',
                    large_text: false,
                    low_data: true,
                    theme: 'light',
                },
            },
        });

        expect(document.querySelectorAll('main img')).toHaveLength(0);
    });

    // Pictures to look at: node_modules/.cache/dorodi-evidence. The folder name is that of the shared helper.
    it.each(
        shots.flatMap((shot) =>
            [390, 1440].flatMap((width) =>
                combinations.map((look) => ({ ...shot, width, ...look })),
            ),
        ),
    )(
        'a picture of $name at $width, $locale, $theme',
        async ({ name, home, width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(<PatientHome {...home} />, {
                locale,
                theme,
                props,
            });
            expectFits(width);
            await shoot(
                `wp26-home-${name}-${width}-${locale}-${theme}.png`,
                width,
                'wp-09',
            );
        },
    );
});
