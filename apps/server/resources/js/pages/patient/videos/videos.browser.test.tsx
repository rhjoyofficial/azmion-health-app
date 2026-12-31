// The health videos of a signed-in patient (plan-WP-23b, WB-32 and WB-33) in a real browser: a phone and a desk, Bangla and English,
// Light and Night, large text, the keyboard alone and little data. The pictures are E-patient-<page>-<width>-<locale>-<theme>.png in
// node_modules/.cache/dorodi-evidence/wp-23/.
import type { ReactElement } from 'react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import {
    patientCard,
    patientVideo,
    patientVideos,
} from '@/kit/test/patient-video-fixtures';
import { siteProps } from '@/kit/test/site-props';
import { COVER, expectTouchSize } from '@/kit/test/video-looks';
import PatientVideos from './index';
import PatientVideo from './show';

const picture = { url: COVER, copies: [] };
const LONG =
    'Sample: how to sit, stand and lift at work so that your back does not hurt in the evening';
const pages: [string, ReactElement][] = [
    [
        'list',
        <PatientVideos
            key="list"
            {...patientVideos({
                videos: [
                    patientCard(1, { picture, title: LONG }),
                    patientCard(2),
                    patientCard(3, {
                        publisher: { name: 'Dorodi', bmdcNumber: null },
                        topic: null,
                    }),
                ],
                olderCursor: 'older',
            })}
        />,
    ],
    [
        'list-empty',
        <PatientVideos
            key="empty"
            {...patientVideos({ videos: [], topics: [], empty: true })}
        />,
    ],
    [
        'video',
        <PatientVideo
            key="video"
            {...patientVideo({ picture, title: LONG, captionsUrl: null })}
        />,
    ],
];
const asked: { url: string; body: unknown }[] = [];
const word = (key: string) => w('en', key);
const press = (key: string) =>
    page.getByRole('button', { name: word(key), exact: true });

beforeEach(() => {
    asked.length = 0;
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined);
    vi.stubGlobal('fetch', async (url: string, { body }: RequestInit) => {
        asked.push({ url, body: JSON.parse((body as string) ?? 'null') });

        return url.endsWith('/play')
            ? new Response(JSON.stringify({ standard: '/s', lowData: '/l' }))
            : new Response(null, { status: 204 });
    });
});

afterEach(() => vi.unstubAllGlobals());

describe.each(pages)('%s', (name, element) => {
    it.each(
        combinations.flatMap((mode) =>
            [360, 1440].map((width) => ({ ...mode, width })),
        ),
    )(
        'fits, reads and can be pressed: $width $locale $theme',
        async ({ width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(element, { locale, theme, url: '/app/videos' });
            await expectNoAxeViolationsAll(document.body);
            expectFits(width);
            expectTouchSize();
            await shoot(
                `E-patient-${name}-${width}-${locale}-${theme}.png`,
                width,
                'wp-23',
            );
        },
    );

    it.each(['bn', 'en'] as const)(
        '360 wide with large text, %s',
        async (locale) => {
            await renderNarrow(element, { locale, url: '/app/videos' });
            await expectFitsNarrow();
            await shoot(`E-patient-${name}-large-${locale}.png`, 360, 'wp-23');
        },
    );
});

it.each(combinations)(
    'the report fits a phone: $locale $theme',
    async ({ locale, theme }) => {
        await page.viewport(360, 780);
        await renderKitPage(<PatientVideo {...patientVideo()} />, {
            locale,
            theme,
        });
        await userEvent.click(
            page.getByRole('button', { name: w(locale, 'videos.report') }),
        );
        await expect.element(page.getByRole('dialog')).toBeVisible();
        await expectNoAxeViolationsAll(document.body);
        expectTouchSize();
        await shoot(
            `E-patient-report-360-${locale}-${theme}.png`,
            360,
            'wp-23',
        );
    },
);

/** Tab until this control has the focus; a control nobody reaches fails here. */
async function tabTo(name: string): Promise<void> {
    for (let presses = 0; presses < 80; presses++) {
        const at = document.activeElement;
        if (
            (at?.getAttribute('aria-label') ?? at?.textContent)?.trim() === name
        ) {
            return;
        }
        await userEvent.keyboard('{Tab}');
    }
    throw new Error(`the keyboard never reaches "${name}"`);
}

it('plays and reports with the keyboard alone', async () => {
    await page.viewport(1440, 900);
    await renderKitPage(
        <PatientVideo {...patientVideo({ captionsUrl: null })} />,
        { url: '/app/videos' },
    );
    await tabTo(word('site_videos.play'));
    await userEvent.keyboard('{Enter}');
    await expect.poll(() => asked).toHaveLength(1);
    expect(asked[0]).toEqual({
        url: patientVideo().play,
        body: { quality: 'standard' },
    });

    await tabTo(word('videos.report'));
    await userEvent.keyboard('{Enter}');
    await expect.element(page.getByRole('dialog')).toBeVisible();
    await userEvent.keyboard('{Escape}');
    await expect.element(page.getByRole('dialog')).not.toBeInTheDocument();
    await expect
        .poll(() => document.activeElement?.textContent)
        .toBe(word('videos.report'));

    await userEvent.keyboard('{Enter}');
    await tabTo(word('videos.report_send'));
    await userEvent.keyboard('{Enter}');
    await expect
        .element(page.getByRole('dialog'))
        .toHaveTextContent(word('videos.reason_missing'));
    expect(asked).toHaveLength(1);
});

it('starts with the small version when the person saves data', async () => {
    await page.viewport(1440, 900);
    await renderKitPage(
        <PatientVideo {...patientVideo({ captionsUrl: null })} />,
        { props: { prefs: { ...siteProps('en').prefs, low_data: true } } },
    );
    await userEvent.click(press('site_videos.play'));
    await expect.poll(() => asked[0]?.body).toEqual({ quality: 'low_data' });
    await expect
        .poll(() => document.querySelector('video')?.getAttribute('src'))
        .toBe('/l');
});
