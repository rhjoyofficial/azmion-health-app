// The list and the page of a booking (group B) in a real browser, as an old person on a small cheap phone sees them: 360 px wide,
// in Bangla with large text (130 %) and in English. Nothing may reach past the right edge, what is pressed is at least 44 px high,
// and axe runs with the contrast rule on real colours.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import BookingList from './list';
import { cancelled, doctorOut, list, shared, show } from './mine-fixtures';
import BookingShow from './show';

const props = {
    auth: { user: { id: 'u1', name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরী' } },
};

const shots: { name: string; render: () => ReactElement }[] = [
    { name: 'list', render: () => <BookingList {...list} /> },
    {
        name: 'list-empty',
        render: () => (
            <BookingList {...list} bookings={{ ...list.bookings, data: [] }} />
        ),
    },
    { name: 'show', render: () => <BookingShow {...show} /> },
    {
        name: 'show-doctor-out',
        render: () => (
            <BookingShow
                {...doctorOut}
                own={{
                    ...doctorOut.own!,
                    bookedBy: {
                        who: 'helper',
                        name: 'আলহাজ্ব মোহাম্মদ ফরিদ উদ্দিন আহমেদ',
                    },
                }}
                earlier={[
                    {
                        from: '2027-01-16T03:00:00Z',
                        to: '2027-01-17T03:00:00Z',
                        movedAt: '2027-01-14T03:00:00Z',
                        doctorCouldNotCome: true,
                    },
                ]}
            />
        ),
    },
    { name: 'show-cancelled', render: () => <BookingShow {...cancelled} /> },
    { name: 'show-shared', render: () => <BookingShow {...shared} /> },
];

/** What a person can press in the page itself. For a radio button of the kit its row is measured: dot and words stand in it. */
function tooSmall(): string[] {
    return [
        ...document.querySelectorAll<HTMLElement>('main button, main a[href]'),
    ]
        .map((one) =>
            one.getAttribute('role') === 'radio'
                ? (one.parentElement ?? one)
                : one,
        )
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 0 && height > 0 && height < 43.5;
        })
        .map((one) => `${one.tagName} ${one.textContent}`);
}

describe('a person’s bookings on a small phone', () => {
    it.each(shots)(
        '$name fits 360 px in Bangla with large text (130 %)',
        async ({ render }) => {
            await page.viewport(360, 800);
            await renderKitPage(render(), {
                locale: 'bn',
                largeText: true,
                props,
            });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );

    it.each(shots)('$name fits 360 px in English', async ({ render }) => {
        await page.viewport(360, 800);
        await renderKitPage(render(), { locale: 'en', props });

        expectFits(360);
        expect(tooSmall()).toEqual([]);
    });

    it.each(shots)(
        '$name passes axe with real colours: Bangla in Night, English in Light',
        async ({ render }) => {
            await page.viewport(360, 800);
            const night = await renderKitPage(render(), {
                locale: 'bn',
                theme: 'dark',
                props,
            });
            await expectNoAxeViolationsAll();
            night.unmount();

            await renderKitPage(render(), { locale: 'en', props });
            await expectNoAxeViolationsAll();
        },
    );

    it('the dialog of a cancel fits, with its two ways for the money', async () => {
        await page.viewport(360, 800);
        await renderKitPage(<BookingShow {...show} />, {
            locale: 'bn',
            largeText: true,
            props,
        });
        await page.getByRole('button', { name: 'পরামর্শ বাতিল করুন' }).click();
        const dialog = page.getByRole('alertdialog');
        await expect.element(dialog).toBeVisible();

        const box = dialog.element().getBoundingClientRect();
        expect(box.left).toBeGreaterThanOrEqual(0);
        expect(box.right).toBeLessThanOrEqual(360);
        await expectNoAxeViolationsAll();
    });

    // Pictures to look at: node_modules/.cache/dorodi-evidence. The folder name is that of the shared helper.
    it.each(
        shots.flatMap((shot) =>
            [360, 1440].flatMap((width) =>
                combinations.map((look) => ({ ...shot, width, ...look })),
            ),
        ),
    )(
        'a picture of $name at $width, $locale, $theme',
        async ({ name, render, width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(render(), {
                locale,
                theme,
                largeText: width === 360,
                props,
            });
            expectFits(width);
            await shoot(
                `wp12a-b-${name}-${width}-${locale}-${theme}.png`,
                width,
                'wp-09',
            );
        },
    );
});
