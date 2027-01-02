// What viewers reported about videos (plan-WP-23b, AD-70): one answer for all reports of a video, and no name anywhere.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { Paginated } from '@/kit/data/list-query';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { reportedVideo } from '@/kit/test/patient-video-fixtures';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ReportedVideo } from '@/types/admin-videos';
import VideoReports from './reports';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const word = (key: string, values = {}) => w('en', key, values);
const page = (...rows: ReportedVideo[]) => {
    const videos: Paginated<ReportedVideo> = {
        data: rows,
        meta: { page: 1, limit: 20, total: rows.length, last_page: 1 },
        links: { first: null, prev: null, next: null, last: null },
    };

    return <VideoReports videos={videos} maxNoteLength={500} />;
};
const press = async (key: string) =>
    userEvent.click(screen.getByRole('button', { name: word(key) }));

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/videos/reports');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    '%s',
    (_name, look) => {
        it('shows the numbers, the reasons and the notes, axe clean, no bare key', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                page(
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
                ),
                { locale: look.locale },
            );
            expect(screen.getByText('Sample note')).toBeVisible();
            expect(
                screen.getByText(w(look.locale, 'video_reports.own')),
            ).toBeVisible();
            expect(
                screen.getAllByRole('button', {
                    name: w(look.locale, 'video_reports.dismiss'),
                }),
            ).toHaveLength(1);
            expect(container.textContent).not.toMatch(
                /video_reports\.|admin_videos\.|_common\./,
            );
            await expectNoAxeViolations(container);
        });
    },
);

it('says that nothing is open', () => {
    renderKit(page());
    expect(screen.getByText(word('video_reports.none'))).toBeVisible();
});

it('keeps the video with one answer for all its reports, with the version of the page', async () => {
    renderKit(page(reportedVideo()));
    await press('video_reports.dismiss');
    await userEvent.click(
        within(screen.getByRole('alertdialog')).getByRole('button', {
            name: word('video_reports.dismiss'),
        }),
    );
    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
        reportedVideo().answer,
        {
            answer: 'dismissed',
            reason: null,
            person_shown: false,
            version: 'W/"one"',
        },
    ]);
});

it('takes the video off with a reason, and closes the reports of one that is off already', async () => {
    const { rerender } = renderKit(page(reportedVideo()));
    await press('video_reports.take_off');
    const box = within(screen.getByRole('alertdialog'));
    await userEvent.type(box.getByRole('textbox'), 'The advice is out of date');
    await userEvent.click(
        box.getByRole('button', { name: word('video_reports.take_off') }),
    );
    expect(post.mock.calls[0]![1]).toEqual({
        answer: 'actioned',
        reason: 'The advice is out of date',
        person_shown: false,
        version: 'W/"one"',
    });

    rerender(
        page(
            reportedVideo({
                state: 'unpublished',
                canComeOff: false,
                version: 'W/"two"',
            }),
        ),
    );
    expect(
        screen.getByRole('button', { name: word('video_reports.close') }),
    ).toBeVisible();
});

it('gives no button and no note to who only reads the numbers', () => {
    renderKit(
        page(reportedVideo({ notes: null, answer: null, version: null })),
    );
    expect(screen.queryByText('Sample note')).toBeNull();
    expect(
        screen.queryByRole('button', { name: word('video_reports.dismiss') }),
    ).toBeNull();
});
