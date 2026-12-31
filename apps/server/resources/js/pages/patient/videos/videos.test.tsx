// The health videos of a signed-in patient (plan-WP-23b, WB-32 and WB-33). The player itself: kit/media/video-player.test.tsx.
import { router } from '@inertiajs/react';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { patientVideo, patientVideos } from '@/kit/test/patient-video-fixtures';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import PatientVideos from './index';
import PatientVideo from './show';

const word = (key: string, values = {}) => w('en', key, values);
const answers = vi.fn<(url: string, init: RequestInit) => Response>();
const film = () => document.querySelector('video')!;
const bodies = () =>
    answers.mock.calls.map(([url, { body }]) => [
        url,
        body === undefined ? null : (JSON.parse(body as string) as unknown),
    ]);
const json = (status: number, body: unknown = null) =>
    new Response(body === null ? null : JSON.stringify(body), { status });

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/app/videos');
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string, init: RequestInit) =>
            Promise.resolve(answers(url, init)),
        ),
    );
    answers.mockImplementation(() =>
        json(200, { standard: '/s?1', lowData: '/l?1' }),
    );
    vi.spyOn(window.screen, 'width', 'get').mockReturnValue(390);
    vi.spyOn(window.screen, 'height', 'get').mockReturnValue(844);
    vi.spyOn(HTMLMediaElement.prototype, 'load').mockReturnValue(undefined);
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined);
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    '%s',
    (_name, look) => {
        it.each([
            ['the list', <PatientVideos key="a" {...patientVideos()} />],
            [
                'an empty list',
                <PatientVideos
                    key="b"
                    {...patientVideos({ videos: [], topics: [], empty: true })}
                />,
            ],
            ['one video', <PatientVideo key="c" {...patientVideo()} />],
        ])('%s: one h1, axe clean, no bare key', async (_page, page) => {
            applyTheme(look.theme);
            const { container } = renderKit(page, { locale: look.locale });

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            expect(container.textContent).not.toMatch(
                /\b(videos|site_videos|nav|common)\.[a-z_]+/,
            );
            await expectNoAxeViolations(container);
        });
    },
);

it('keeps the language in every question to the list, and begins anew in the other one', async () => {
    renderKit(
        <PatientVideos
            {...patientVideos({
                olderCursor: 'older-one',
                filters: { q: 'sleep', topic: null, language: 'en' },
            })}
        />,
    );
    // oxlint-disable-next-line typescript/unbound-method
    const get = vi.mocked(router.get);
    await userEvent.click(
        screen.getByRole('button', { name: word('site_videos.older') }),
    );
    expect(get.mock.calls[0]!.slice(0, 2)).toEqual([
        '/app/videos',
        { q: 'sleep', cursor: 'older-one', language: 'en' },
    ]);
    await userEvent.click(screen.getByText('বাংলা'));
    expect(get.mock.calls[1]!.slice(0, 2)).toEqual([
        '/app/videos',
        { language: 'bn' },
    ]);
});

it('asks for the addresses at the press, says which version plays, and counts the end once', async () => {
    renderKit(<PatientVideo {...patientVideo()} />);
    expect(answers).not.toHaveBeenCalled();
    fireEvent.click(
        screen.getByRole('button', { name: word('site_videos.play') }),
    );
    // A phone starts with the small version.
    await waitFor(() => expect(film()).toHaveAttribute('src', '/l?1'));
    fireEvent.ended(film());
    fireEvent.ended(film());

    await waitFor(() => expect(answers).toHaveBeenCalledTimes(2));
    const { play, complete } = patientVideo();
    expect(bodies()).toEqual([
        [play, { quality: 'low_data' }],
        [complete, { quality: 'low_data' }],
    ]);
});

it('says that the video is gone when its doctor may not be booked any more', async () => {
    answers.mockImplementation(() => json(404));
    renderKit(<PatientVideo {...patientVideo()} />);
    fireEvent.click(
        screen.getByRole('button', { name: word('site_videos.play') }),
    );
    expect(await screen.findByRole('alert')).toHaveTextContent(
        word('site_videos.gone'),
    );
});

it('says it in plain words when the doctor is suspended while the film plays', async () => {
    renderKit(<PatientVideo {...patientVideo()} />);
    fireEvent.click(
        screen.getByRole('button', { name: word('site_videos.play') }),
    );
    await waitFor(() => expect(film()).toHaveAttribute('src', '/l?1'));
    // The next piece is refused; the element says only that it cannot go on.
    answers.mockImplementation(() => json(404));
    fireEvent.error(film());

    expect(await screen.findByText(word('site_videos.gone'))).toBeVisible();
    expect(answers.mock.calls.at(-1)![0]).toBe('/l?1');
});

it('gives the subtitles to the player and leads to the doctor, and a company video has no doctor', () => {
    const { rerender } = renderKit(<PatientVideo {...patientVideo()} />);
    expect(film().querySelector('track')).toHaveAttribute(
        'src',
        patientVideo().captionsUrl,
    );
    expect(
        screen.getByRole('link', { name: word('videos.book') }),
    ).toHaveAttribute('href', patientVideo().bookHref);

    rerender(
        <PatientVideo
            {...patientVideo({
                bookHref: null,
                captionsUrl: null,
                report: null,
            })}
        />,
    );
    expect(film().querySelector('track')).toBeNull();
    expect(
        screen.queryByRole('link', { name: word('videos.book') }),
    ).toBeNull();
    expect(
        screen.queryByRole('button', { name: word('videos.report') }),
    ).toBeNull();
});

describe('reporting a video', () => {
    const open = async () => {
        renderKit(<PatientVideo {...patientVideo()} />);
        await userEvent.click(
            screen.getByRole('button', { name: word('videos.report') }),
        );

        return within(screen.getByRole('dialog'));
    };

    it('needs a reason, sends it with the note once, and says thank you', async () => {
        answers.mockImplementation(() => json(204));
        const box = await open();
        const send = box.getByRole('button', {
            name: word('videos.report_send'),
        });
        await userEvent.click(send);
        expect(answers).not.toHaveBeenCalled();
        expect(box.getByText(word('videos.reason_missing'))).toBeVisible();

        await userEvent.click(box.getByLabelText(word('videos.reason.other')));
        await userEvent.type(
            box.getByRole('textbox'),
            '  The sound is missing ',
        );
        await userEvent.dblClick(send);
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(bodies()).toEqual([
            [
                patientVideo().report!.url,
                { reason: 'other', note: 'The sound is missing' },
            ],
        ]);
    });

    it('keeps the words when no answer came, and tries again with the same key', async () => {
        answers.mockImplementation(() => json(500));
        const box = await open();
        await userEvent.click(box.getByLabelText(word('videos.reason.other')));
        const send = box.getByRole('button', {
            name: word('videos.report_send'),
        });
        await userEvent.click(send);
        expect(
            await box.findByText(word('videos.report_failed')),
        ).toBeVisible();
        await userEvent.click(send);
        await waitFor(() => expect(answers).toHaveBeenCalledTimes(2));
        const [first, second] = answers.mock.calls.map(
            ([, { headers }]) =>
                (headers as Record<string, string>)['Idempotency-Key'],
        );
        expect(first).toBeTruthy();
        expect(second).toBe(first);
    });

    it('shows the words of the server when the video was reported before', async () => {
        answers.mockImplementation(() =>
            json(409, {
                code: 'already_reported',
                detail: 'You have already reported this video.',
            }),
        );
        const box = await open();
        await userEvent.click(box.getByLabelText(word('videos.reason.other')));
        await userEvent.click(
            box.getByRole('button', { name: word('videos.report_send') }),
        );
        expect(
            await box.findByText('You have already reported this video.'),
        ).toBeVisible();
    });
});
