// The doctor's video pages (plan-WP-23, 23a; Figma DC-33 and DC-34) in a real browser: a phone and a desk, Bangla and English, Light
// and Night; nothing past the edge, axe with the real colours, nothing too small to press. The pictures are
// D-<page>-<width>-<locale>-<theme>.png in node_modules/.cache/dorodi-evidence/wp-23/.
import type { ReactElement } from 'react';
import { router } from '@inertiajs/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import {
    film,
    myVideo,
    myVideoMarked,
    myVideoRow,
    myVideos,
    preview,
    uploadUrls,
} from '@/kit/test/video-fixtures';
import { COVER, expectTouchSize } from '@/kit/test/video-looks';
import { VIDEO_STATES } from '@/kit/media/video-parts';
import type { MyVideoActions } from '@/types/console-videos';
import EditVideo from './edit';
import MyVideos from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const watch = { ...preview(), coverUrl: COVER, captionsUrl: null };
const own = myVideo().actions;
const none: MyVideoActions = {
    save: null,
    upload: null,
    anotherFilm: null,
    cover: null,
    captions: null,
    filmCover: null,
    removeCaptions: null,
    website: own.website,
    takeBack: null,
    withdraw: null,
    remove: null,
    back: own.back,
};

const pages: [string, ReactElement][] = [
    [
        'list',
        <MyVideos
            key="list"
            {...myVideos({
                videos: {
                    ...myVideos().videos,
                    data: VIDEO_STATES.map((state, index) =>
                        myVideoRow({
                            state,
                            href: `/console/videos/${index}`,
                            coverUrl: index % 3 === 0 ? null : COVER,
                        }),
                    ),
                },
            })}
        />,
    ],
    [
        'list-empty',
        <MyVideos
            key="empty"
            {...myVideos({
                videos: { ...myVideos().videos, data: [] },
                create: null,
                isSuspended: true,
            })}
        />,
    ],
    [
        'draft',
        <EditVideo
            key="draft"
            {...myVideo({
                state: 'draft',
                film: film('uploading'),
                preview: null,
                submit: null,
                actions: { ...own, upload: uploadUrls() },
            })}
        />,
    ],
    [
        'processing',
        <EditVideo
            key="processing"
            {...myVideo({
                state: 'processing',
                film: { ...film('waiting'), isSlow: true },
                preview: null,
                submit: null,
                actions: { ...own, remove: null, anotherFilm: null },
            })}
        />,
    ],
    ['ready', <EditVideo key="ready" {...myVideo({ preview: watch })} />],
    [
        'published',
        <EditVideo
            key="published"
            {...myVideo({
                state: 'published',
                preview: watch,
                submit: null,
                submittedAt: '2027-01-13T04:00:00Z',
                publishedAt: '2027-01-14T10:30:00Z',
                views: 412,
                isHiddenWithDoctor: true,
                website: {
                    isAllowed: true,
                    isPublicNow: true,
                    needsCaptions: false,
                },
                actions: { ...none, withdraw: '/console/videos/x/withdraw' },
            })}
        />,
    ],
    [
        'sent-back',
        <EditVideo
            key="sent-back"
            {...myVideo({
                state: 'rejected',
                preview: watch,
                submit: null,
                submittedAt: '2027-01-13T04:00:00Z',
                sentBack: {
                    note: 'The number for high blood pressure in minute two is wrong.\nPlease say 140 over 90.',
                    at: '2027-01-14T04:00:00Z',
                },
                actions: { ...own, remove: null },
            })}
        />,
    ],
    ['gone', <EditVideo key="gone" {...myVideoMarked()} />],
];

describe.each(pages)('%s', (name, element) => {
    it.each(
        combinations.flatMap((mode) =>
            [360, 1440].map((width) => ({ ...mode, width })),
        ),
    )(
        'fits, reads and can be pressed: $width $locale $theme',
        async ({ width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(element, { locale, theme });
            await expectNoAxeViolationsAll(document.body);
            expectFits(width);
            expectTouchSize();
            await shoot(
                `D-console-${name}-${width}-${locale}-${theme}.png`,
                width,
                'wp-23',
            );
        },
    );
});

describe.each(['bn', 'en'] as const)(
    '360 wide with large text, %s',
    (locale) => {
        it.each(pages)('%s', async (name, element) => {
            await renderNarrow(element, { locale });
            await expectFitsNarrow();
            await shoot(`D-console-${name}-large-${locale}.png`, 360, 'wp-23');
        });
    },
);

const word = (key: string) => w('en', key);
/** The names of what the Tab key reaches in the page, in this order. */
async function walk(): Promise<string[]> {
    const names: string[] = [];
    const main = document.querySelector('main')!;
    main.focus();

    for (let step = 0; step < 60; step++) {
        await userEvent.keyboard('{Tab}');
        const now = document.activeElement;

        if (now === null || !main.contains(now)) {
            break;
        }
        const label = now.id
            ? document.querySelector(`label[for="${CSS.escape(now.id)}"]`)
            : null;
        names.push(
            (label ?? now).textContent!.trim() ||
                now.getAttribute('aria-label')!,
        );
    }

    return names;
}

it('the keyboard goes through the page as it is read: film, words, files, preview, website, sending, deleting', async () => {
    await page.viewport(1440, 900);
    await renderKitPage(<EditVideo {...myVideo({ preview: watch })} />);
    const names = await walk();
    const order = [
        'console_videos.back',
        'videos_common.form.another',
        'videos_common.form.title',
        'videos_common.form.save',
        'videos_common.form.subtitles_save',
        'videos_common.form.cover_save',
        'console_videos.website_switch',
        'console_videos.send_button',
        'videos_common.form.remove',
    ].map((key) => names.findIndex((name) => name.startsWith(word(key))));

    expect(order).not.toContain(-1);
    expect(order).toEqual([...order].sort((a, b) => a - b));
});

describe('the sheet of a new video', () => {
    it.each(
        combinations.flatMap((mode) =>
            [360, 1440].map((width) => ({ ...mode, width })),
        ),
    )('fits: $width $locale $theme', async ({ width, locale, theme }) => {
        await page.viewport(width, 900);
        await renderKitPage(<MyVideos {...myVideos()} />, {
            locale,
            theme,
        });
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'console_videos.new'),
            }),
        );
        await expect
            .poll(() => document.querySelector('[role="dialog"]'))
            .not.toBeNull();
        await expectNoAxeViolationsAll(document.body);
        expectTouchSize();
        await shoot(
            `D-console-new-${width}-${locale}-${theme}.png`,
            width,
            'wp-23',
        );
    });
});

describe('the switch for the website while the line is slow', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('shows and keeps the last press, and the video can be sent meanwhile', async () => {
        const waiting: (() => void)[] = [];
        const said: unknown[] = [];
        vi.stubGlobal('fetch', (_url: string, init: RequestInit) => {
            said.push(JSON.parse(init.body as string));

            return new Promise<Response>((resolve) =>
                waiting.push(() =>
                    resolve(new Response(null, { status: 204 })),
                ),
            );
        });
        const video = myVideo({ preview: watch });
        await page.viewport(360, 900);
        await renderKitPage(<EditVideo {...video} />);
        const toggle = page.getByRole('switch', {
            name: word('console_videos.website_switch'),
        });
        const saving = page.getByText(word('console_videos.website_saving'));

        await userEvent.click(toggle);
        await expect.element(toggle).not.toBeChecked();
        await expect.element(saving).toBeVisible();
        await shoot('D-console-website-waits-360-en-light.png', 360, 'wp-23');
        await userEvent.click(toggle);
        await userEvent.click(toggle);
        expect(said).toEqual([{ allowed: false }]);

        for (const { text } of video.submit!.promises) {
            await userEvent.click(page.getByRole('checkbox', { name: text }));
        }
        await userEvent.click(
            page.getByRole('button', {
                name: word('console_videos.send_button'),
            }),
        );
        expect(post.mock.calls.at(-1)![1]).not.toHaveProperty('public_allowed');

        waiting.shift()!();
        await expect.element(saving).not.toBeInTheDocument();
        await expect.element(toggle).not.toBeChecked();
        // The last press is the one that was sent: nothing more to say.
        expect(said).toEqual([{ allowed: false }]);
    });
});
