// The page of one own video (plan-WP-23, 23a; Figma DC-34), state by state: what it says, which buttons are there, and what goes to
// the server. The upload field has its own tests; here a stand-in shows what it was given.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen, within } from '@testing-library/react';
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
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import {
    film,
    myVideo,
    myVideoMarked,
    uploadUrls,
} from '@/kit/test/video-fixtures';
import type {
    MyVideoActions,
    MyVideoPageProps,
    VideoState,
} from '@/types/console-videos';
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

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const word = (key: string, values = {}) => w('en', key, values);
const button = (key: string) => screen.getByRole('button', { name: word(key) });
const noButton = (key: string) =>
    expect(screen.queryByRole('button', { name: word(key) })).toBeNull();
const dialog = () => within(screen.getByRole('alertdialog'));
const title = () =>
    screen.getByRole('textbox', {
        name: like('en', 'videos_common.form.title'),
    });
const posted = () => post.mock.calls.at(-1)!;
const visited = () => visit.mock.calls.at(-1)!;
const heard = () =>
    (post.mock.calls.at(-1)?.[2] ??
        visit.mock.calls.at(-1)?.[1]) as Required<VisitOptions>;

const base = myVideo().actions.back + '/x';
const none: MyVideoActions = {
    save: null,
    upload: null,
    anotherFilm: null,
    cover: null,
    captions: null,
    filmCover: null,
    removeCaptions: null,
    website: `${base}/public-allowed`,
    takeBack: null,
    withdraw: null,
    remove: null,
    back: '/console/videos',
};
const own = myVideo().actions;

/** One good page of every state. */
const pages: Record<VideoState, MyVideoPageProps> = {
    draft: myVideo({
        state: 'draft',
        film: film('none'),
        preview: null,
        submit: null,
        actions: { ...own, upload: uploadUrls(), anotherFilm: null },
    }),
    processing: myVideo({
        state: 'processing',
        film: film('waiting'),
        preview: null,
        submit: null,
        actions: { ...own, remove: null, anotherFilm: null },
    }),
    failed: myVideo({
        state: 'failed',
        film: film('failed'),
        preview: null,
        submit: null,
    }),
    ready: myVideo(),
    in_review: myVideo({
        state: 'in_review',
        submit: null,
        submittedAt: '2027-01-13T04:00:00Z',
        actions: { ...none, takeBack: `${base}/take-back` },
    }),
    rejected: myVideo({
        state: 'rejected',
        submit: null,
        submittedAt: '2027-01-13T04:00:00Z',
        sentBack: {
            note: 'The number in minute two is wrong.',
            at: '2027-01-14T04:00:00Z',
        },
        actions: { ...own, remove: null },
    }),
    published: myVideo({
        state: 'published',
        submit: null,
        submittedAt: '2027-01-13T04:00:00Z',
        publishedAt: '2027-01-14T10:30:00Z',
        views: 412,
        website: { isAllowed: true, isPublicNow: true, needsCaptions: false },
        actions: { ...none, withdraw: `${base}/withdraw` },
    }),
    unpublished: myVideo({
        state: 'unpublished',
        submit: null,
        submittedAt: '2027-01-13T04:00:00Z',
        publishedAt: '2027-01-14T10:30:00Z',
        views: 412,
        takenOff: {
            by: 'staff',
            reason: 'The music is not yours.',
            at: '2027-01-15T04:00:00Z',
        },
        actions: { ...own, remove: null },
    }),
};

beforeEach(() => {
    vi.clearAllMocks();
    field.mounts = 0;
    field.props = undefined;
    setPageProps({}, '/console/videos/x');
});

describe.each(Object.entries(pages))('%s', (state, props) => {
    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'says where it stands and what comes next, axe clean: %s',
        async (_name, look) => {
            applyTheme(look.theme);
            const { container } = renderKit(<EditVideo {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getByText(
                    w(look.locale, `videos_common.state.${state}`),
                ),
            ).toBeInTheDocument();
            expect(
                screen.getByText(
                    w(look.locale, `console_videos.next.${state}`),
                ),
            ).toBeInTheDocument();
            expect(container.textContent).not.toMatch(/_videos\.|_common\./);
            await expectNoAxeViolations(container);
        },
    );
});

it('does not say the title in the head line: a title stays out of the history of the browser', () => {
    renderKit(<EditVideo {...pages.ready} />);

    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
        word('console_videos.one'),
    );
});

describe('the film', () => {
    it('is chosen here while the video takes one, and the page comes fresh when it is whole', () => {
        renderKit(<EditVideo {...pages.draft} />);

        expect(field.props).toMatchObject({
            upload: uploadUrls(),
            limits: pages.draft.limits,
            film: film('none'),
        });
        expect(field.props!.promises).toBeUndefined();
        act(() => field.props!.onWhole());
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('is on its way: the top of the page asks for no film meanwhile', () => {
        renderKit(<EditVideo {...pages.draft} />);
        const next = (key: string) =>
            screen.queryByText(word(`console_videos.next.${key}`));
        expect(next('draft')).toBeInTheDocument();

        act(() => field.props!.onSending!(true));
        expect(next('sending')).toBeInTheDocument();
        expect(next('draft')).toBeNull();

        act(() => field.props!.onSending!(false));
        expect(next('draft')).toBeInTheDocument();
    });

    it('waits with its place, and says that the page may be closed', async () => {
        renderKit(<EditVideo {...pages.processing} />);

        expect(
            screen.getByText(
                word('videos_common.form.film_place', { place: 2 }),
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(word('videos_common.form.film_leave')),
        ).toBeInTheDocument();
        await userEvent.click(button('videos_common.form.look_again'));
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('says when it takes longer than usual', () => {
        renderKit(
            <EditVideo
                {...pages.processing}
                film={{ ...film('preparing'), isSlow: true }}
            />,
        );

        expect(
            screen.getByText(word('videos_common.form.film_slow')),
        ).toBeInTheDocument();
    });

    it('says nothing of a film that is not there beside the field, which may be sending one', () => {
        renderKit(<EditVideo {...pages.draft} film={film('none')} />);

        expect(
            screen.queryByText(word('videos_common.form.film_none')),
        ).toBeNull();
    });

    it('says why it failed', () => {
        renderKit(<EditVideo {...pages.failed} />);

        expect(
            screen.getByText(film('failed').failedBecause!),
        ).toBeInTheDocument();
    });

    it('asks nothing of the doctor when it failed on our side', () => {
        renderKit(
            <EditVideo
                {...pages.failed}
                film={{ ...film('failed'), waitsForStaff: true }}
            />,
        );

        expect(
            screen.getByText(word('console_videos.next.failed_ours')),
        ).toBeInTheDocument();
        expect(
            screen.queryByText(word('console_videos.next.failed')),
        ).toBeNull();
    });

    it('is thrown away only after one more question, with the version, and the field starts new', async () => {
        const draft = {
            ...pages.draft,
            film: film('uploading'),
            actions: { ...pages.draft.actions, anotherFilm: own.anotherFilm },
        };
        renderKit(<EditVideo {...draft} />);
        await userEvent.click(button('videos_common.form.another'));
        expect(post).not.toHaveBeenCalled();
        const before = field.mounts;
        await userEvent.click(
            dialog().getByRole('button', {
                name: word('videos_common.form.another_confirm'),
            }),
        );

        expect(posted().slice(0, 2)).toEqual([
            own.anotherFilm,
            { version: draft.version },
        ]);
        expect(field.mounts).toBeGreaterThan(before);
    });
});

describe('the text', () => {
    it('is saved with the version it stands on, and a running upload is not touched', async () => {
        renderKit(<EditVideo {...pages.draft} />);
        await userEvent.clear(title());
        await userEvent.type(title(), 'A better title');
        await userEvent.click(button('videos_common.form.save'));

        const [url, options] = visited();
        expect(url).toBe(own.save);
        expect(options).toMatchObject({
            method: 'patch',
            data: {
                title: 'A better title',
                description: 'Sit quietly for five minutes first.',
                topic_id: pages.draft.text.topicId,
                language: 'bn',
                has_speech: true,
                version: pages.draft.version,
            },
            preserveState: true,
        });
        expect(field.mounts).toBe(1);
    });

    it('stays when the video was changed in another tab, and is held back until the fresh one is loaded', async () => {
        const { rerender } = renderKit(<EditVideo {...pages.ready} />);
        await userEvent.clear(title());
        await userEvent.type(title(), 'My typing');
        setPageProps(
            { errors: { stale_write: 'Someone else changed this.' } },
            '/console/videos/x',
        );
        rerender(
            <EditVideo
                {...pages.ready}
                version={'W/"new"'}
                text={{ ...pages.ready.text, title: 'From the other tab' }}
            />,
        );

        expect(title()).toHaveValue('My typing');
        expect(button('videos_common.form.save')).toBeDisabled();
        await userEvent.click(button('admin_common.changed_elsewhere.reload'));
        expect(title()).toHaveValue('From the other tab');
    });

    it('says on top when a write came too late', () => {
        setPageProps(
            { errors: { stale_write: 'Someone else changed this.' } },
            '/console/videos/x',
        );
        renderKit(<EditVideo {...pages.ready} />);

        expect(screen.getByText('Someone else changed this.')).toBeVisible();
    });

    it.each(['rejected', 'unpublished'] as const)(
        'opens a video that is %s again, also without a change',
        async (state) => {
            renderKit(<EditVideo {...pages[state]} />);
            await userEvent.click(button('videos_common.form.save_reopen'));

            expect(visited()[0]).toBe(own.save);
        },
    );

    it('is only read while somebody watches it or patients see it', () => {
        renderKit(<EditVideo {...pages.in_review} />);

        expect(screen.queryByRole('textbox')).toBeNull();
        expect(
            screen.getAllByText(pages.in_review.text.title)[0],
        ).toBeInTheDocument();
        noButton('videos_common.form.save');
    });
});

describe('sending', () => {
    const tickAll = async () => {
        for (const { text } of myVideo().submit!.promises) {
            await userEvent.click(screen.getByRole('checkbox', { name: text }));
        }
    };

    it('needs all three ticks, says so, and goes to the first that is missing', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        const [first, second] = myVideo().submit!.promises;
        await userEvent.click(
            screen.getByRole('checkbox', { name: first!.text }),
        );
        await userEvent.click(button('console_videos.send_button'));

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText(word('videos_common.problem.promises_missing')),
        ).toBeInTheDocument();
        const box = screen.getByRole('checkbox', { name: second!.text });
        expect(box).toHaveFocus();
        // A screen reader reads it with the box it goes to.
        expect(box).toBeInvalid();
        expect(box).toHaveAccessibleDescription(
            like('en', 'videos_common.problem.promises_missing'),
        );
    });

    it('sends the ticks, the wording and the version, once, and nothing about the website', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        await tickAll();
        await userEvent.dblClick(button('console_videos.send_button'));

        expect(post).toHaveBeenCalledTimes(1);
        expect(posted().slice(0, 2)).toEqual([
            pages.ready.submit!.url,
            {
                promises: { rights: true, people: true, general: true },
                wording_version: '2026-12-3',
                version: pages.ready.version,
            },
        ]);
        expect(heard().headers['Idempotency-Key']).toMatch(/^[0-9a-f-]{36}$/);
    });

    it('waits for typing that is not saved', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        await tickAll();
        await userEvent.type(title(), '!');
        await userEvent.click(button('console_videos.send_button'));

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText(word('console_videos.send_typed')),
        ).toBeInTheDocument();
    });

    it('starts again without ticks when the video was changed meanwhile', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        await tickAll();
        await userEvent.click(button('console_videos.send_button'));
        act(() => {
            heard().onError({ stale_write: 'Someone else changed this.' });
            heard().onFinish({} as never);
        });

        for (const box of screen.getAllByRole('checkbox')) {
            if (box.id.startsWith('promise-')) {
                expect(box).not.toBeChecked();
            }
        }
    });

    describe('the ticks count for one film and one wording', () => {
        const promises = () =>
            pages.ready.submit!.promises.map(({ text }) =>
                screen.getByRole('checkbox', { name: text }),
            );
        const expectEmpty = () => {
            for (const box of promises()) {
                expect(box).not.toBeChecked();
            }
        };
        const ticked = async () => {
            const page = renderKit(<EditVideo {...pages.ready} />);
            await tickAll();

            for (const box of promises()) {
                expect(box).toBeChecked();
            }

            return page;
        };

        it('another film begins with empty ticks, also when this page did not see the old one go', async () => {
            const { rerender } = await ticked();
            rerender(
                <EditVideo
                    {...pages.ready}
                    preview={{
                        ...pages.ready.preview!,
                        bytes: { standard: 5_000_001, lowData: 2_000_001 },
                    }}
                />,
            );

            expectEmpty();
        });

        it('so does another length', async () => {
            const { rerender } = await ticked();
            rerender(
                <EditVideo
                    {...pages.ready}
                    film={{ ...pages.ready.film, seconds: 59 }}
                />,
            );

            expectEmpty();
        });

        it('a film that failed in between leaves no tick', async () => {
            const { rerender } = await ticked();
            rerender(<EditVideo {...pages.failed} />);
            rerender(<EditVideo {...pages.ready} />);

            expectEmpty();
        });

        it('new words begin with empty ticks', async () => {
            const { rerender } = await ticked();
            rerender(
                <EditVideo
                    {...pages.ready}
                    submit={{
                        ...pages.ready.submit!,
                        wordingVersion: '2027-02-1',
                    }}
                />,
            );

            expectEmpty();
        });

        it('coming back with Back begins with empty ticks, also when the browser kept the whole page', async () => {
            const { unmount } = await ticked();
            act(() => {
                window.dispatchEvent(
                    Object.assign(new Event('pageshow'), { persisted: true }),
                );
            });
            expectEmpty();

            unmount();
            renderKit(<EditVideo {...pages.ready} />);
            expectEmpty();
        });

        it.each([
            ['a refusal', () => heard().onError({ form: 'Not now.' })],
            ['no answer', () => heard().onNetworkError({} as never)],
        ])('every send begins with empty ticks: %s', async (_name, answer) => {
            await ticked();
            await userEvent.click(button('console_videos.send_button'));
            act(() => {
                answer();
                heard().onFinish({} as never);
            });

            expectEmpty();
        });

        it('saved text keeps the ticks: it is the same film and the same words', async () => {
            const { rerender } = await ticked();
            rerender(<EditVideo {...pages.ready} version={'W/"new"'} />);

            for (const box of promises()) {
                expect(box).toBeChecked();
            }
        });
    });

    it('a send the server knows already opens the page of the video again', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        await tickAll();
        await userEvent.click(button('console_videos.send_button'));
        act(() => {
            heard().onHttpException({
                status: 303,
                headers: { 'idempotent-replayed': 'true' },
                data: '',
            } as never);
            heard().onFinish({} as never);
        });

        const there = visit.mock.calls.at(-1)!;
        expect(there[0]).toBe('/console/videos/x');
        expect(there[1]).not.toHaveProperty('preserveState', true);
    });

    it('says that it may be checked first, whether or not approval is on, and never why', () => {
        const { rerender } = renderKit(<EditVideo {...pages.ready} />);
        expect(
            screen.getByText(word('console_videos.send_approval')),
        ).toBeInTheDocument();
        rerender(
            <EditVideo
                {...pages.ready}
                submit={{ ...pages.ready.submit!, needsApproval: false }}
            />,
        );

        expect(
            screen.getByText(word('videos_common.may_be_checked')),
        ).toBeInTheDocument();
    });
});

describe('the public website', () => {
    type Answer = (status: number, body?: unknown) => void;
    let answers: Answer[];
    let sent: unknown[];
    const box = () =>
        screen.getByRole('switch', {
            name: word('console_videos.website_switch'),
        });
    const saving = () =>
        screen.queryByText(word('console_videos.website_saving'));
    /** The server answers the oldest request that waits. */
    const answer = (status: number, body?: unknown) =>
        act(async () => {
            answers.shift()!(status, body);
            await new Promise((done) => setTimeout(done));
        });
    const loaded = () => reload.mock.calls.at(-1)![0] as Required<VisitOptions>;

    beforeEach(() => {
        answers = [];
        sent = [];
        vi.stubGlobal(
            'fetch',
            vi.fn(
                (url: string, init: RequestInit) =>
                    new Promise<Response>((resolve, reject) => {
                        sent.push(
                            init.method === 'GET'
                                ? ['GET', url]
                                : [
                                      init.method,
                                      url,
                                      JSON.parse(init.body as string),
                                  ],
                        );
                        answers.push((status, body) =>
                            status === 0
                                ? reject(new TypeError('no line'))
                                : resolve(
                                      new Response(
                                          body === undefined
                                              ? null
                                              : JSON.stringify(body),
                                          { status },
                                      ),
                                  ),
                        );
                    }),
            ),
        );
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('takes a no at once, says that it waits, and then loads what the page shows of the website', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        await userEvent.click(box());

        expect(sent).toEqual([['PUT', own.website, { allowed: false }]]);
        expect(box()).not.toBeChecked();
        expect(saving()).toBeInTheDocument();

        await answer(204);
        expect(saving()).toBeNull();
        expect(box()).not.toBeChecked();
        expect(
            screen.getByText(word('videos_common.form.saved')),
        ).toBeInTheDocument();
        expect(reload).toHaveBeenCalledTimes(1);
        expect(loaded().only).toEqual(['website']);
    });

    it('keeps the last press while the answer is slow', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        await userEvent.click(box());
        await userEvent.click(box());

        expect(box()).toBeChecked();
        expect(sent).toHaveLength(1);

        await answer(204);
        expect(sent[1]).toEqual(['PUT', own.website, { allowed: true }]);
        expect(box()).toBeChecked();
        expect(saving()).toBeInTheDocument();
        expect(reload).not.toHaveBeenCalled();

        await answer(204);
        expect(sent).toHaveLength(2);
        expect(box()).toBeChecked();
        expect(saving()).toBeNull();
    });

    it('sends the last press also when the one before it was refused', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        await userEvent.click(box());
        await userEvent.click(box());
        await answer(500);

        expect(sent[1]).toEqual(['PUT', own.website, { allowed: true }]);
        await answer(204);
        expect(screen.queryByRole('alert')).toBeNull();
        expect(box()).toBeChecked();
    });

    it('goes back to what the server has when it says no, and says so', async () => {
        renderKit(
            <EditVideo
                {...pages.ready}
                website={{ ...pages.ready.website, isAllowed: false }}
            />,
        );
        await userEvent.click(box());
        await answer(403, {
            code: 'doctor_suspended',
            detail: 'Your work is paused.',
        });

        expect(box()).not.toBeChecked();
        expect(screen.getByRole('alert')).toHaveTextContent(
            word('console_videos.website_failed'),
        );
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Your work is paused.',
        );
        expect(loaded().only).toEqual(['website']);
    });

    describe('nobody knows whether the press arrived', () => {
        const unsure = () =>
            screen.queryByText(word('console_videos.website_unsure'));
        const online = () =>
            act(async () => {
                window.dispatchEvent(new Event('online'));
                await new Promise((done) => setTimeout(done));
            });

        it.each([0, 500, 503])(
            'after %i: no old value as certain and no words of a machine, and the truth as soon as the line is back',
            async (status) => {
                renderKit(<EditVideo {...pages.published} />);
                await userEvent.click(box());
                await userEvent.click(
                    dialog().getByRole('button', {
                        name: word('console_videos.website_off.confirm'),
                    }),
                );
                await answer(status, { message: 'Server Error' });

                expect(unsure()).toBeInTheDocument();
                expect(screen.queryByText(/Server Error/)).toBeNull();
                expect(box()).not.toBeChecked();
                // It is not known now.
                expect(
                    screen.queryByText(word('console_videos.website_now')),
                ).toBeNull();
                expect(reload).not.toHaveBeenCalled();

                await online();
                expect(sent[1]).toEqual(['GET', none.website]);
                await answer(200, { allowed: false });
                expect(unsure()).toBeNull();
                expect(box()).not.toBeChecked();
                expect(
                    screen.getByText(word('videos_common.form.saved')),
                ).toBeInTheDocument();
                expect(loaded().only).toEqual(['website']);
            },
        );

        it('it did not arrive: the switch goes back, and says so', async () => {
            renderKit(<EditVideo {...pages.ready} />);
            await userEvent.click(box());
            await answer(0);
            await online();
            await answer(200, { allowed: true });

            expect(unsure()).toBeNull();
            expect(box()).toBeChecked();
            expect(screen.getByRole('alert')).toHaveTextContent(
                word('console_videos.website_failed'),
            );
        });

        it('it asks again by itself, more and more seldom, and a new press ends the asking', async () => {
            vi.useFakeTimers({
                toFake: ['setTimeout', 'clearTimeout'],
                shouldAdvanceTime: true,
            });
            const user = userEvent.setup({
                advanceTimers: vi.advanceTimersByTime,
            });

            try {
                renderKit(<EditVideo {...pages.ready} />);
                await user.click(box());
                await answer(0);
                await act(() => vi.advanceTimersByTimeAsync(2100));
                expect(sent).toHaveLength(2);
                await answer(0);
                await act(() => vi.advanceTimersByTimeAsync(2100));
                expect(sent).toHaveLength(2);
                await act(() => vi.advanceTimersByTimeAsync(2100));
                expect(sent).toHaveLength(3);
                expect(unsure()).toBeInTheDocument();

                // The question is still on its way: its answer is about the press before.
                await user.click(box());
                expect(sent[3]).toEqual([
                    'PUT',
                    own.website,
                    { allowed: true },
                ]);
                await answer(200, { allowed: false });
                expect(box()).toBeChecked();
                expect(saving()).toBeInTheDocument();
                await answer(204);
                expect(box()).toBeChecked();
                await act(() => vi.advanceTimersByTimeAsync(60_000));
                expect(sent).toHaveLength(4);
            } finally {
                vi.useRealTimers();
            }
        });

        it('asks no more when the page is left', async () => {
            const { unmount } = renderKit(<EditVideo {...pages.ready} />);
            await userEvent.click(box());
            await answer(0);
            unmount();
            await online();

            expect(sent).toHaveLength(1);
        });
    });

    it('offers a sign-in beside the page when nobody is signed in any more', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        await userEvent.click(box());
        await answer(401);

        expect(box()).toBeChecked();
        const link = within(screen.getByRole('alert')).getByRole('link', {
            name: like('en', 'auth.sign_in_again'),
        });
        expect(link).toHaveAttribute('href', '/console/sign-in');
        expect(link).toHaveAttribute('target', '_blank');
        expect(reload).not.toHaveBeenCalled();
    });

    it('asks once more before a no takes the video off the website', async () => {
        renderKit(<EditVideo {...pages.published} />);
        await userEvent.click(box());
        expect(sent).toEqual([]);
        await userEvent.click(
            dialog().getByRole('button', {
                name: word('console_videos.website_off.confirm'),
            }),
        );

        expect(sent).toEqual([['PUT', none.website, { allowed: false }]]);
    });

    it('says that subtitles are missing as soon as the answer is yes, not before', async () => {
        renderKit(
            <EditVideo
                {...pages.ready}
                website={{ ...pages.ready.website, isAllowed: false }}
            />,
        );
        const missing = () =>
            screen.queryByText(word('console_videos.website_captions'));
        expect(missing()).toBeNull();

        await userEvent.click(box());
        expect(missing()).toBeInTheDocument();
    });
});

describe('back, off and away', () => {
    it('takes a sent video back', async () => {
        renderKit(<EditVideo {...pages.in_review} />);
        await userEvent.click(button('console_videos.take_back'));

        expect(posted()[0]).toBe(pages.in_review.actions.takeBack);
    });

    it('takes a published video off with a reason', async () => {
        renderKit(<EditVideo {...pages.published} />);
        await userEvent.click(button('console_videos.withdraw'));
        const confirm = dialog().getByRole('button', {
            name: word('console_videos.withdraw'),
        });
        expect(confirm).toBeDisabled();
        await userEvent.type(dialog().getByRole('textbox'), 'It is outdated');
        await userEvent.click(confirm);

        expect(posted().slice(0, 2)).toEqual([
            pages.published.actions.withdraw,
            { reason: 'It is outdated' },
        ]);
    });

    it('says in the dialog what the server refused, and keeps it open', async () => {
        renderKit(<EditVideo {...pages.published} />);
        await userEvent.click(button('console_videos.withdraw'));
        await userEvent.type(dialog().getByRole('textbox'), 'It is outdated');
        await userEvent.click(
            dialog().getByRole('button', {
                name: word('console_videos.withdraw'),
            }),
        );
        act(() => {
            heard().onError({ form: 'This video has moved on.' });
            heard().onFinish({} as never);
        });

        expect(dialog().getByRole('alert')).toHaveTextContent(
            'This video has moved on.',
        );
        expect(dialog().getByRole('textbox')).toHaveValue('It is outdated');
    });

    it('deletes a video that was never sent, after one more question', async () => {
        renderKit(<EditVideo {...pages.ready} />);
        await userEvent.click(button('videos_common.form.remove'));
        expect(visit).not.toHaveBeenCalled();
        await userEvent.click(
            dialog().getByRole('button', {
                name: word('videos_common.form.remove_confirm'),
            }),
        );

        expect(visited()[0]).toBe(own.remove);
        expect(visited()[1]).toMatchObject({
            method: 'delete',
            data: { version: pages.ready.version },
        });
    });
});

describe('what others did', () => {
    it('shows the note of the reviewer and who took it off, without a name', () => {
        const { rerender } = renderKit(<EditVideo {...pages.rejected} />);
        expect(
            screen.getByText('The number in minute two is wrong.'),
        ).toBeInTheDocument();
        rerender(<EditVideo {...pages.unpublished} />);

        expect(screen.getByText('The music is not yours.')).toBeInTheDocument();
        expect(
            screen.getByText(
                word('console_videos.taken_off.staff', { date: '15/01/2027' }),
            ),
        ).toBeInTheDocument();
    });

    it('a film that is gone: why, and nothing to press but the way back', () => {
        renderKit(<EditVideo {...myVideoMarked()} />);

        expect(
            screen.getByText('A person in the background can be recognised.'),
        ).toBeInTheDocument();
        expect(screen.getByText(film('gone').goneBecause!)).toBeInTheDocument();
        expect(
            screen.getByText(word('videos_common.problem.film_gone')),
        ).toBeInTheDocument();
        expect(
            screen.queryByText(word('console_videos.next.rejected')),
        ).toBeNull();
        const main = within(screen.getByRole('main'));
        expect(main.queryAllByRole('button')).toEqual([]);
        // The film is never published again: a yes for the public website would promise what cannot happen.
        expect(main.queryAllByRole('switch')).toEqual([]);
        expect(
            screen.queryByRole('heading', {
                name: word('console_videos.website'),
            }),
        ).toBeNull();
        expect(
            screen.getByRole('link', { name: word('console_videos.back') }),
        ).toHaveAttribute('href', '/console/videos');
    });

    it('the work of the doctor is paused: says so where there is nothing to press', () => {
        renderKit(
            <EditVideo
                {...pages.ready}
                submit={null}
                actions={{ ...none, website: own.website }}
            />,
        );

        expect(
            screen.getByText(word('videos_common.problem.doctor_suspended')),
        ).toBeInTheDocument();
        expect(
            screen.queryByText(word('console_videos.next.ready')),
        ).toBeNull();
    });

    it('is published but not to be seen while the doctor cannot be booked', () => {
        renderKit(<EditVideo {...pages.published} isHiddenWithDoctor />);

        expect(
            screen.getByText(word('console_videos.hidden')),
        ).toBeInTheDocument();
    });
});

it('leads the focus to the state when a press changed it', () => {
    const { rerender } = renderKit(<EditVideo {...pages.ready} />);
    rerender(<EditVideo {...pages.in_review} />);

    expect(
        screen.getByRole('heading', { level: 2, name: pages.ready.text.title }),
    ).toHaveFocus();
});
