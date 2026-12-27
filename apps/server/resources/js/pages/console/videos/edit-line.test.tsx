// The presses of the doctor's page go one after the other (plan-WP-23, 23a): a browser that sends a second one ends the first, and
// what is saved makes the page of the second one old. The switch for the website stands beside this line (edit.test.tsx).
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import {
    act,
    fireEvent,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import type { FilmUploadProps } from '@/kit/media/film-upload';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { film, myVideo, uploadUrls } from '@/kit/test/video-fixtures';
import type { MyVideoPageProps } from '@/types/console-videos';
import EditVideo from './edit';

const field = vi.hoisted(() => ({
    mounts: 0,
    props: undefined as FilmUploadProps | undefined,
}));

vi.mock('@/kit/media/film-upload', async () => {
    const { useEffect } = await import('react');

    return {
        FilmUpload: (props: FilmUploadProps) => {
            field.props = props;
            useEffect(() => {
                field.mounts += 1;
            }, []);

            return <p>upload field</p>;
        },
    };
});

const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('@/kit/feedback/toast', () => ({ toast }));

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const word = (key: string, values = {}) => w('en', key, values);
const button = (key: string) => screen.getByRole('button', { name: word(key) });
const title = () =>
    screen.getByRole('textbox', {
        name: like('en', 'videos_common.form.title'),
    });
const { actions: own, version: first } = myVideo();

/** Every write that left, in its order: the address and the version it stands on. */
function writes(): [string, unknown][] {
    return [
        ...post.mock.calls.map(([url, data], at) => ({
            url,
            data,
            order: post.mock.invocationCallOrder[at]!,
        })),
        ...visit.mock.calls.map(([url, options], at) => ({
            url,
            data: (options as VisitOptions).data,
            order: visit.mock.invocationCallOrder[at]!,
        })),
    ]
        .sort((a, b) => a.order - b.order)
        .map(({ url, data }) => [
            url as string,
            (data as { version?: string }).version,
        ]);
}

function heard(): Required<VisitOptions> {
    const at = (mock: typeof post | typeof visit) =>
        mock.mock.invocationCallOrder.at(-1) ?? 0;

    return (at(post) > at(visit)
        ? post.mock.calls.at(-1)![2]
        : visit.mock.calls.at(-1)![1]) as unknown as Required<VisitOptions>;
}

let page: MyVideoPageProps;
let rerender: (ui: React.ReactElement) => void;

function open(over: Partial<MyVideoPageProps> = {}) {
    page = myVideo(over);
    ({ rerender } = renderKit(<EditVideo {...page} />));
}

/** The page comes with these values, as Inertia draws it before it tells the write. */
function fresh(over: Partial<MyVideoPageProps>) {
    page = { ...page, ...over };
    rerender(<EditVideo {...page} />);
}

function taken(over: Partial<MyVideoPageProps>) {
    const options = heard();
    fresh(over);
    act(() => {
        options.onSuccess({ props: page } as never);
        options.onFinish({} as never);
    });
}

function refused(errors: Record<string, string>) {
    const options = heard();
    act(() => {
        options.onError(errors);
        options.onFinish({} as never);
    });
}

async function choose(label: string, name: string, type: string) {
    await userEvent.upload(
        screen.getByLabelText(like('en', label)),
        new File(['WEBVTT'], name, { type }),
    );
}
const chooseSubtitles = () =>
    choose('videos_common.form.subtitles', 'one.vtt', 'text/vtt');
const chooseCover = () =>
    choose('videos_common.form.cover', 'one.png', 'image/png');
const ticks = () =>
    page.submit!.promises.map(({ text }) =>
        screen.getByRole('checkbox', { name: text }),
    );
const tickAll = async () => {
    for (const tick of ticks()) {
        await userEvent.click(tick);
    }
};

beforeEach(() => {
    vi.clearAllMocks();
    field.props = undefined;
    setPageProps({}, '/console/videos/x');
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('two presses one after the other', () => {
    it('the second waits for the answer of the first, shows that it waits, and goes with the fresh version', async () => {
        open();
        await userEvent.type(title(), '!');
        await chooseSubtitles();
        await userEvent.click(button('videos_common.form.save'));
        await userEvent.click(button('videos_common.form.subtitles_save'));

        expect(writes()).toEqual([[own.save, first]]);
        expect(button('videos_common.form.subtitles_save')).toHaveAttribute(
            'aria-busy',
            'true',
        );

        taken({
            version: 'W/"2"',
            text: { ...page.text, title: `${page.text.title}!` },
        });
        expect(writes()).toEqual([
            [own.save, first],
            [own.captions, 'W/"2"'],
        ]);
        expect(button('videos_common.form.save')).toBeEnabled();

        taken({ version: 'W/"3"' });
        expect(toast.success.mock.calls).toEqual([
            [word('videos_common.form.saved')],
            [word('videos_common.form.subtitles_saved')],
        ]);
        expect(button('videos_common.form.subtitles_save')).toBeEnabled();
    });

    it('"Send it" after "Save the text" goes after the save', async () => {
        open();
        await tickAll();
        await userEvent.type(title(), '!');
        await userEvent.click(button('videos_common.form.save'));
        await userEvent.click(button('console_videos.send_button'));
        expect(writes()).toHaveLength(1);
        expect(button('console_videos.send_button')).toHaveAttribute(
            'aria-busy',
            'true',
        );

        taken({
            version: 'W/"2"',
            text: { ...page.text, title: `${page.text.title}!` },
        });
        expect(writes()[1]).toEqual([page.submit!.url, 'W/"2"']);
    });

    it('"Send it" does not go after a save when something was typed meanwhile', async () => {
        open();
        await tickAll();
        await userEvent.type(title(), '!');
        await userEvent.click(button('videos_common.form.save'));
        await userEvent.click(button('console_videos.send_button'));
        const saved = title().getAttribute('value')!;
        await userEvent.type(title(), '?');
        taken({ version: 'W/"2"', text: { ...page.text, title: saved } });

        expect(writes()).toHaveLength(1);
        expect(
            screen.getByText(word('console_videos.send_typed')),
        ).toBeInTheDocument();
        expect(button('console_videos.send_button')).toBeEnabled();
        ticks().forEach((tick) => expect(tick).toBeChecked());
    });

    it('a second press of the same button is no second write', async () => {
        open();
        await chooseSubtitles();
        await userEvent.dblClick(button('videos_common.form.save'));
        await userEvent.dblClick(button('videos_common.form.subtitles_save'));
        taken({ version: 'W/"2"' });
        taken({ version: 'W/"3"' });

        expect(writes()).toHaveLength(2);
    });
});

it('three presses at the same moment all go, in their order', async () => {
    open();
    await chooseSubtitles();
    await chooseCover();
    act(() => {
        fireEvent.click(button('videos_common.form.save'));
        fireEvent.click(button('videos_common.form.subtitles_save'));
        fireEvent.click(button('videos_common.form.cover_save'));
    });
    taken({ version: 'W/"2"' });
    taken({ version: 'W/"3"' });
    taken({ version: 'W/"4"' });

    expect(writes()).toEqual([
        [own.save, first],
        [own.captions, 'W/"2"'],
        [own.cover, 'W/"3"'],
    ]);
    expect(toast.success).toHaveBeenCalledTimes(3);
});

describe('the first does not go through', () => {
    const waits = async () => {
        open();
        await tickAll();
        await chooseSubtitles();
        await userEvent.type(title(), '!');
        await userEvent.click(button('videos_common.form.save'));
        await userEvent.click(button('videos_common.form.subtitles_save'));
        await userEvent.click(button('console_videos.send_button'));
    };
    const notSent = () =>
        screen.queryAllByText(word('videos_common.form.not_sent_after'));

    it('refused: what waits behind it does not go, and each says so', async () => {
        await waits();
        refused({ title: 'Too short.' });

        expect(writes()).toHaveLength(1);
        expect(notSent()).toHaveLength(2);
        expect(button('videos_common.form.subtitles_save')).toBeEnabled();
        expect(button('console_videos.send_button')).toBeEnabled();
        // They were not used up by a send that never left.
        ticks().forEach((tick) => expect(tick).toBeChecked());

        await userEvent.click(button('videos_common.form.subtitles_save'));
        expect(writes()[1]).toEqual([own.captions, first]);
        expect(notSent()).toHaveLength(1);
    });

    it('without an answer: the same', async () => {
        await waits();
        const options = heard();
        act(() => {
            options.onNetworkError(new Error('gone'));
            options.onFinish({} as never);
        });

        expect(writes()).toHaveLength(1);
        expect(notSent()).toHaveLength(2);
    });
});

describe('after an answer that never came', () => {
    /** The answer to the question whether the server works again. */
    let look: (status: number) => Promise<void>;
    let asked: string[];

    const lose = async () => {
        open();
        await userEvent.type(title(), '!');
        await userEvent.click(button('videos_common.form.save'));
        const options = heard();
        act(() => {
            options.onNetworkError(new Error('gone'));
            options.onFinish({} as never);
        });
    };

    beforeEach(() => {
        asked = [];
        vi.stubGlobal(
            'fetch',
            (url: string, { method }: RequestInit) =>
                new Promise<Response>((resolve, reject) => {
                    asked.push(`${method} ${url}`);
                    look = (status) =>
                        act(async () => {
                            if (status === 0) {
                                reject(new TypeError('no line'));
                            } else {
                                resolve(new Response('<html>', { status }));
                            }
                            await new Promise((done) => setTimeout(done));
                        });
                }),
        );
    });

    it('the next press looks first how the video stands: the own save is not "somebody else"', async () => {
        await lose();
        await chooseSubtitles();
        await userEvent.click(button('videos_common.form.subtitles_save'));
        expect(asked).toEqual(['GET /console/videos/x']);
        expect(writes()).toHaveLength(1);

        await look(200);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(writes()).toHaveLength(1);
        // The save had arrived.
        fresh({
            version: 'W/"2"',
            text: { ...page.text, title: `${page.text.title}!` },
        });
        act(() => {
            const options = reload.mock.calls[0]![0] as Required<VisitOptions>;
            options.onFinish({} as never);
        });

        expect(writes()[1]).toEqual([own.captions, 'W/"2"']);
        expect(
            screen.queryByText(word('admin_common.changed_elsewhere.title')),
        ).toBeNull();

        // Now it is known: the next one asks nothing.
        taken({ version: 'W/"3"' });
        await userEvent.click(button('videos_common.form.save'));
        expect(asked).toHaveLength(1);
        expect(writes()).toHaveLength(3);
    });

    it.each([
        [0, 'videos_common.form.no_answer'],
        [503, 'videos_common.form.server_failed'],
    ])(
        'nothing goes and nothing is lost while the server does not answer: %i',
        async (status, words) => {
            await lose();
            await userEvent.click(button('videos_common.form.save'));
            await look(status);

            // Loaded now, an error page would take the place of this one, with everything that was typed.
            expect(reload).not.toHaveBeenCalled();
            expect(writes()).toHaveLength(1);
            expect(screen.getByRole('alert')).toHaveTextContent(word(words));
            expect(button('videos_common.form.save')).toBeEnabled();
            expect(title()).toHaveValue(`${page.text.title}!`);
        },
    );
});

describe('the video has moved on when the turn comes', () => {
    it('a button that is gone by then says that nothing was sent', async () => {
        open();
        await tickAll();
        await userEvent.click(button('console_videos.send_button'));
        await userEvent.click(button('videos_common.form.remove'));
        await userEvent.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: word('videos_common.form.remove_confirm'),
            }),
        );
        taken({
            version: 'W/"2"',
            state: 'in_review',
            submit: null,
            actions: { ...own, save: null, remove: null, takeBack: '/back' },
        });

        expect(writes()).toHaveLength(1);
        expect(toast.error).toHaveBeenCalledExactlyOnceWith(
            word('videos_common.form.not_sent_gone'),
        );
    });

    it('text that waited behind "Send it" is not shown as if it were saved', async () => {
        open();
        await tickAll();
        await userEvent.click(button('console_videos.send_button'));
        await userEvent.type(title(), ' new words');
        await userEvent.click(button('videos_common.form.save'));
        taken({
            version: 'W/"2"',
            state: 'in_review',
            submit: null,
            actions: { ...own, save: null, remove: null, takeBack: '/back' },
        });

        expect(writes()).toHaveLength(1);
        expect(toast.error).toHaveBeenCalledTimes(1);
        expect(screen.queryByText(/new words/)).toBeNull();
    });
});

describe('a film that is not the right one', () => {
    const begun = {
        state: 'draft',
        film: film('uploading'),
        preview: null,
        submit: null,
        actions: { ...own, upload: uploadUrls(), anotherFilm: null },
    } as const;

    it('the page comes fresh, with "Take another film", and the field keeps its words', () => {
        open(begun);
        const before = field.mounts;
        act(() => field.props!.onOtherFilm!());
        expect(reload).toHaveBeenCalledTimes(1);
        fresh({ actions: { ...begun.actions, anotherFilm: own.anotherFilm } });

        expect(button('videos_common.form.another')).toBeEnabled();
        expect(field.mounts).toBe(before);
    });

    it('stopped: the page forgets it, and the field may take the next one meanwhile', () => {
        open(begun);
        const before = field.mounts;
        act(() => field.props!.onStopped!());
        expect(reload).toHaveBeenCalledTimes(1);
        fresh({ film: film('none') });

        expect(field.mounts).toBe(before);
    });
});

describe('the film of this page', () => {
    const draft = {
        state: 'draft',
        film: film('none'),
        preview: null,
        submit: null,
        actions: { ...own, upload: uploadUrls(), anotherFilm: null },
    } as const;

    it('is handed over between two writes, not beside one: it makes the page old as well', async () => {
        open(draft);
        await userEvent.click(button('videos_common.form.save'));
        const handOver = vi.fn(() => Promise.resolve('whole'));
        let end: unknown;
        void field.props!.inTurn!(handOver).then((result) => {
            end = result;
        });
        expect(handOver).not.toHaveBeenCalled();

        taken({ version: 'W/"2"' });
        expect(handOver).toHaveBeenCalledTimes(1);
        await waitFor(() => expect(end).toBe('whole'));
    });

    it('the page of the whole film comes before the next write', async () => {
        open(draft);
        act(() => field.props!.onWhole());
        expect(reload).toHaveBeenCalledTimes(1);
        await userEvent.click(button('videos_common.form.save'));
        expect(writes()).toEqual([]);

        fresh({ version: 'W/"2"' });
        act(() => {
            const options = reload.mock.calls[0]![0] as Required<VisitOptions>;
            options.onFinish({} as never);
        });
        expect(writes()).toEqual([[own.save, 'W/"2"']]);
    });

    it('its page is loaded also when the write before it was refused', async () => {
        open(draft);
        await userEvent.click(button('videos_common.form.save'));
        act(() => field.props!.onWhole());
        expect(reload).not.toHaveBeenCalled();
        refused({ title: 'Too short.' });

        expect(reload).toHaveBeenCalledTimes(1);
    });
});
