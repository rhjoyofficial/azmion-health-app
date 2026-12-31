// The video pages of the staff (plan-WP-23, 23a; Figma AD-67, AD-68, AD-69, AD-71) in a real browser: a phone and a desk, Bangla and
// English, Light and Night; also the videos whose words staff may not read. The pictures are
// D-<page>-<width>-<locale>-<theme>.png in node_modules/.cache/dorodi-evidence/wp-23/.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import { reportedVideo } from '@/kit/test/patient-video-fixtures';
import {
    film,
    libraryRow,
    libraryRowNotSent,
    libraryVideo,
    libraryVideoForEditor,
    libraryVideoMarked,
    libraryVideoNotSent,
    myVideo,
    preview,
    queueRow,
    uploadUrls,
    videoLibrary,
    videoReview,
    videoToReview,
    videoTopics,
} from '@/kit/test/video-fixtures';
import { COVER, expectTouchSize } from '@/kit/test/video-looks';
import VideoLibrary from './index';
import VideoReports from './reports';
import ReviewVideos from './review';
import ShowVideo from './show';
import VideoTopics from './topics';

const watch = { ...preview('admin'), coverUrl: COVER, captionsUrl: null };
const doctors = libraryVideo({
    publisher: libraryRow().publisher,
    text: myVideo().text,
    topics: [],
    preview: watch,
    submittedAt: '2027-01-13T04:00:00Z',
    rounds: videoToReview().rounds,
    actions: {
        ...libraryVideo().actions,
        save: null,
        cover: null,
        captions: null,
    },
});

const [waits, waitsToo] = videoReview().queue.data;
const review = videoReview({
    queue: {
        ...videoReview().queue,
        data: [waits!, { ...waitsToo!, href: '/admin/videos/review?video=2' }],
    },
    open: videoToReview({ preview: watch, isKnownFilm: true }),
});

const pages: [string, ReactElement, string?][] = [
    [
        'reports',
        <VideoReports
            key="reports"
            maxNoteLength={500}
            videos={{
                data: [
                    reportedVideo(),
                    reportedVideo({
                        title: 'Sample video of the staff member',
                        href: '/admin/videos/own',
                        isOwn: true,
                        people: null,
                        reasons: [],
                        notes: null,
                        answer: null,
                        version: null,
                        firstAt: null,
                        isUrgent: false,
                    }),
                ],
                meta: { page: 1, limit: 20, total: 2, last_page: 1 },
                links: { first: null, prev: null, next: null, last: null },
            }}
        />,
        '/admin/videos/reports',
    ],
    [
        'library',
        <VideoLibrary
            key="library"
            {...videoLibrary({
                videos: {
                    ...videoLibrary().videos,
                    data: [
                        ...videoLibrary().videos.data.slice(0, 1),
                        libraryRowNotSent({ href: '/admin/videos/2' }),
                        libraryRow({
                            coverUrl: COVER,
                            isPublic: true,
                            publisher: {
                                kind: 'doctor',
                                title: 'Dr.',
                                name: 'Sample Rahman',
                                bmdcNumber: 'SAMPLE-0001',
                                isListed: false,
                            },
                        }),
                    ],
                },
            })}
        />,
    ],
    [
        'show-company-draft',
        <ShowVideo
            key="draft"
            {...libraryVideo({
                state: 'draft',
                film: film('none'),
                preview: null,
                isPublic: false,
                publishedAt: null,
                views: null,
                actions: {
                    ...libraryVideo().actions,
                    unpublish: null,
                    upload: uploadUrls('admin'),
                    promises: {
                        wordingVersion: '2026-12-3',
                        items: myVideo().submit!.promises,
                    },
                    remove: '/admin/videos/x',
                },
            })}
        />,
    ],
    ['show-doctor', <ShowVideo key="doctor" {...doctors} />],
    ['show-not-sent', <ShowVideo key="not" {...libraryVideoNotSent()} />],
    ['show-editor', <ShowVideo key="editor" {...libraryVideoForEditor()} />],
    ['show-marked', <ShowVideo key="marked" {...libraryVideoMarked()} />],
    [
        'show-still-live',
        <ShowVideo
            key="live"
            {...libraryVideoMarked({
                personShown: {
                    ...libraryVideoMarked().personShown!,
                    stillLive: [
                        {
                            title: 'Sample: washing hands',
                            href: '/admin/videos/2',
                        },
                        {
                            title: 'Sample: how to measure your blood pressure at home before breakfast and in the evening',
                            href: '/admin/videos/3',
                        },
                    ],
                },
            })}
        />,
    ],
    [
        'show-company-closed',
        <ShowVideo
            key="closed"
            {...libraryVideo({
                state: 'failed',
                film: film('failed'),
                failedBecauseForStaff:
                    'This film was removed before, because it shows a person who may not be shown. It is not published. Send another film.',
                preview: null,
                isPublic: false,
                publishedAt: null,
                views: null,
                sameFilm: [
                    {
                        what: 'person_shown',
                        title: 'Sample: how to measure your blood pressure at home',
                        href: '/admin/videos/2',
                    },
                    {
                        what: 'taken_off',
                        title: null,
                        href: '/admin/videos/3',
                    },
                ],
                actions: {
                    ...libraryVideo().actions,
                    unpublish: null,
                    anotherFilm: '/admin/videos/x/another-film',
                    remove: '/admin/videos/x',
                },
            })}
        />,
    ],
    [
        'show-stuck',
        <ShowVideo
            key="stuck"
            {...libraryVideoNotSent({
                state: 'processing',
                film: { ...film('preparing'), isSlow: true },
                failedBecauseForStaff: null,
                stuck: { minutes: 95, attempt: 2 },
                actions: {
                    ...libraryVideoNotSent().actions,
                    tryAgain: null,
                    giveUp: '/admin/videos/x/run/give-up',
                },
            })}
        />,
    ],
    ['review', <ReviewVideos key="review" {...review} />, queueRow().href],
    [
        'review-closed',
        <ReviewVideos
            key="review-closed"
            {...review}
            open={{ ...review.open!, isClosedFilm: true }}
        />,
        queueRow().href,
    ],
    [
        'review-list',
        <ReviewVideos key="list" {...review} open={null} />,
        '/admin/videos/review',
    ],
    ['topics', <VideoTopics key="topics" {...videoTopics()} />],
];

describe.each(pages)('%s', (name, element, url = '/admin/videos') => {
    it.each(
        combinations.flatMap((mode) =>
            [360, 1440].map((width) => ({ ...mode, width })),
        ),
    )(
        'fits, reads and can be pressed: $width $locale $theme',
        async ({ width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(element, { locale, theme, url });
            await expectNoAxeViolationsAll(document.body);
            expectFits(width);
            expectTouchSize();
            await shoot(
                `D-admin-${name}-${width}-${locale}-${theme}.png`,
                width,
                'wp-23',
            );
        },
    );
});

describe.each(['bn', 'en'] as const)(
    '360 wide with large text, %s',
    (locale) => {
        it.each(pages)('%s', async (name, element, url = '/admin/videos') => {
            await renderNarrow(element, { locale, url });
            await expectFitsNarrow();
            await shoot(`D-admin-${name}-large-${locale}.png`, 360, 'wp-23');
        });
    },
);

it('on a phone the open video stands alone, with a way back to the queue', async () => {
    await page.viewport(360, 780);
    await renderKitPage(<ReviewVideos {...review} />, { url: queueRow().href });
    const queue = document.querySelector('main ul')!;
    const back = page.getByRole('link', {
        name: w('en', 'admin_videos.review.queue_back'),
    });

    expect(queue.checkVisibility()).toBe(false);
    await expect.element(back).toBeVisible();
    await page.viewport(1440, 900);
    expect(queue.checkVisibility()).toBe(true);
    await expect.element(back).not.toBeInTheDocument();
});

describe('taking a video off, with a person who may not be shown', () => {
    it.each(
        combinations.flatMap((mode) =>
            [360, 1440].map((width) => ({ ...mode, width })),
        ),
    )(
        'both questions fit, and the last one starts on "Back": $width $locale $theme',
        async ({ width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(<ShowVideo {...doctors} />, { locale, theme });
            const press = (key: string) =>
                userEvent.click(
                    page
                        .getByRole('button', {
                            name: w(locale, key),
                            exact: true,
                        })
                        .last(),
                );
            await press('admin_videos.unpublish');
            await userEvent.type(
                page.getByRole('alertdialog').getByRole('textbox'),
                'A face is seen',
            );
            await userEvent.click(
                page.getByRole('alertdialog').getByRole('checkbox'),
            );
            await expectNoAxeViolationsAll(document.body);
            expectTouchSize();
            await shoot(
                `D-admin-off-1-${width}-${locale}-${theme}.png`,
                width,
                'wp-23',
            );
            await press('admin_videos.unpublish');
            await expect
                .poll(() => document.activeElement?.textContent)
                .toBe(w(locale, 'admin_videos.sure_back'));
            await expectNoAxeViolationsAll(document.body);
            await shoot(
                `D-admin-off-2-${width}-${locale}-${theme}.png`,
                width,
                'wp-23',
            );
        },
    );
});
