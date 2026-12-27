// The field for the film of a video (plan-WP-23 decisions 1 to 4). How the pieces travel is send-film.test.ts.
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
import { w } from '@/kit/test/lang-words';
import { SIGNED_OUT_EVENT } from '@/lib/page-activity';
import { SessionTimeoutDialog } from '@/kit/auth/session-timeout-dialog';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { siteProps } from '@/kit/test/site-props';
import { film, limits, uploadUrls } from '@/kit/test/video-fixtures';
import type { Locale } from '@/types/ui-kit';
import { useState } from 'react';
import { FilmUpload } from './film-upload';
import type { FilmUploadProps } from './film-upload';
import { FakeFilmServer, filmFile, OTHER_VIDEO } from '@/kit/test/film-server';

const MB = 1024 * 1024;
let server: FakeFilmServer;

beforeEach(() => {
    server = new FakeFilmServer();
    server.install();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

function show(props: Partial<FilmUploadProps> = {}, locale: Locale = 'en') {
    setPageProps(siteProps(locale));
    const onWhole = vi.fn();
    const shown = renderKit(
        <FilmUpload
            upload={uploadUrls()}
            limits={limits}
            film={film('none')}
            onWhole={onWhole}
            {...props}
        />,
        { locale },
    );
    const input = shown.container.querySelector(
        'input[type="file"]',
    ) as HTMLInputElement;

    return {
        ...shown,
        onWhole,
        input,
        choose: (file: File) =>
            fireEvent.change(input, { target: { files: [file] } }),
    };
}

/** Cancel, and yes to the question: a part has arrived. */
async function stop() {
    await userEvent.click(
        screen.getByRole('button', { name: w('en', 'forms.file.cancel') }),
    );
    await userEvent.click(
        within(screen.getByRole('alertdialog')).getByRole('button', {
            name: w('en', 'videos_common.upload.stop_confirm'),
        }),
    );
}

const begun = film('uploading');
begun.uploaded = {
    bytes: 8 * MB,
    ofBytes: 20 * MB,
    until: '2027-01-17T06:00:00Z',
    isOwn: true,
};
const ofColleague = film('uploading');
ofColleague.uploaded = { ...begun.uploaded, isOwn: false };
const ticked = {
    wordingVersion: '2026-12-3',
    given: { rights: true, people: true, general: true },
};

describe('FilmUpload', () => {
    it.each(['en', 'bn'] as const)(
        'says what may be chosen, in %s',
        async (locale) => {
            const { container, input } = show({}, locale);
            expect(
                screen.getByRole('button', {
                    name: new RegExp(w(locale, 'videos_common.upload.choose')),
                }),
            ).toBeEnabled();
            expect(container).toHaveTextContent(
                locale === 'en'
                    ? /2,000 MB and 15 minutes/
                    : /2,000 MB ও 15 মিনিট/,
            );
            expect(container).not.toHaveTextContent('videos_common');
            expect(input.accept).toContain('.mov');
            await expectNoAxeViolations(container);
        },
    );

    it('sends the film and calls onWhole once', async () => {
        const { choose, onWhole, container } = show();
        choose(filmFile('a', 2500));
        expect(
            await screen.findByText(w('en', 'videos_common.upload.keep_open')),
        ).toBeInTheDocument();
        await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
        expect(screen.getByText(/^Uploaded/)).toBeInTheDocument();
        expect(server.runs).toBe(1);
        await expectNoAxeViolations(container);
    });

    it('tells the page while a film is on its way', async () => {
        const onSending = vi.fn();
        server.next('PUT 2', 'silent');
        const { choose } = show({ onSending });
        choose(filmFile('a', 2500));
        await waitFor(() => expect(server.calls).toContain('PUT 2'));
        expect(onSending).toHaveBeenLastCalledWith(true);
        await stop();
        expect(onSending).toHaveBeenLastCalledWith(false);
        await act(async () => undefined);
        expect(server.calls).not.toContain('PUT 3');
    });

    it('asks for the same film again after a break, with what is there', () => {
        const { container } = show({ film: begun });
        expect(
            screen.getByRole('button', {
                name: new RegExp(w('en', 'videos_common.upload.choose_same')),
            }),
        ).toBeEnabled();
        expect(container).toHaveTextContent(/8\.0 MB of 20\.0 MB/);
        // 06:00 UTC is noon in Dhaka.
        expect(container).toHaveTextContent(/17\/01\/2027.*12:00/);
    });

    describe('the wrong film', () => {
        const button = (key: string) =>
            screen.findByRole('button', { name: new RegExp(w('en', key)) });
        const press = async (key: string) => userEvent.click(await button(key));
        const inDialog = (key: string) =>
            userEvent.click(
                within(screen.getByRole('alertdialog')).getByRole('button', {
                    name: w('en', key),
                }),
            );
        const sent = (name: string) =>
            server.calls.filter((call) => call === name).length;

        it('stopped in the first seconds: another one is chosen at once, and the server has heard of the stop before', async () => {
            server.next('POST open', 'slow');
            const onStopped = vi.fn();
            const { choose, onWhole } = show({ onStopped });
            choose(filmFile('a', 2500));
            await waitFor(() => expect(sent('POST open')).toBe(1));
            await press('forms.file.cancel');
            expect(screen.queryByRole('alertdialog')).toBeNull();
            await button('videos_common.upload.choose');
            choose(filmFile('b', 1500));
            expect(sent('DELETE film')).toBe(0);
            // Only now the server opens the first one. Heard before that, the stop would have found nothing.
            server.release();

            await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
            expect(server.size).toBe(1500);
            expect(server.calls.slice(0, 3)).toEqual([
                'POST open',
                'DELETE film',
                'POST open',
            ]);
            expect(onStopped).toHaveBeenCalledTimes(1);
        });

        it('asks before it throws away what has arrived, and then takes another one', async () => {
            server.next('PUT 2', 'silent');
            const { choose, container, onWhole } = show();
            choose(filmFile('a', 2500));
            await waitFor(() => expect(server.calls).toContain('PUT 2'));
            await press('forms.file.cancel');
            expect(screen.getByRole('alertdialog')).toHaveTextContent(
                /1 KB of this film is here already/,
            );
            expect(sent('DELETE film')).toBe(0);
            await expectNoAxeViolations(document.body);
            await inDialog('videos_common.upload.stop_confirm');

            await waitFor(() => expect(sent('DELETE film')).toBe(1));
            await waitFor(async () =>
                expect(
                    await button('videos_common.upload.choose'),
                ).toHaveFocus(),
            );
            expect(container).not.toHaveTextContent(/is here already/);
            choose(filmFile('b', 1500));
            await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
            expect(server.size).toBe(1500);
        });

        it('goes on while the question stands, and when it is kept', async () => {
            server.next('PUT 2', 'slow');
            const { choose, onWhole } = show();
            choose(filmFile('a', 2500));
            await waitFor(() => expect(server.calls).toContain('PUT 2'));
            await press('forms.file.cancel');
            await inDialog('common.actions.cancel');
            await press('forms.file.cancel');
            server.release();

            await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
            // The question is over with the film.
            expect(screen.queryByRole('alertdialog')).toBeNull();
            expect(sent('DELETE film')).toBe(0);
        });

        it.each([
            ['a doctor', undefined],
            ['the staff', ticked],
        ])(
            'says to %s what it costs, and tells the server also of the piece on its way',
            async (who, promises) => {
                server.next('PUT 2', 'silent');
                const { choose } = show({ promises });
                choose(filmFile('a', 2500));
                await waitFor(() => expect(server.calls).toContain('PUT 2'));
                await press('forms.file.cancel');
                const counts = w('en', 'videos_common.upload.stop_counts');

                if (who === 'a doctor') {
                    expect(screen.getByRole('alertdialog')).toHaveTextContent(
                        counts,
                    );
                } else {
                    expect(
                        screen.getByRole('alertdialog'),
                    ).not.toHaveTextContent(counts);
                }
                await inDialog('videos_common.upload.stop_confirm');
                await waitFor(() => expect(server.stoppedWith).toEqual([2000]));
            },
        );

        /** Cancelled before the page knows that another tab has sent two pieces of it. */
        const stopTooSoon = async (props: Partial<FilmUploadProps> = {}) => {
            const file = filmFile('a', 2500);
            server.next('POST open', 'slow');
            const shown = show(props);
            shown.choose(file);
            await waitFor(() => expect(sent('POST open')).toBe(1));
            await server.has(file, 1, 2);
            await press('forms.file.cancel');
            expect(screen.queryByRole('alertdialog')).toBeNull();

            return shown;
        };
        const question = async () =>
            expect(await screen.findByRole('alertdialog')).toHaveTextContent(
                /2 KB of this film is here already/,
            );

        it('asks after all when the server says that more is there than the page knew, and throws it away only after a yes', async () => {
            const onStopped = vi.fn();
            const { container } = await stopTooSoon({ onStopped });
            server.release();
            await question();
            expect(server.pieces.size).toBe(2);
            expect(onStopped).not.toHaveBeenCalled();
            // The other tab goes on sending while somebody reads. One yes is enough all the same.
            await server.has(filmFile('a', 2500), 1, 2, 3);
            await inDialog('videos_common.upload.stop_confirm');

            await waitFor(() => expect(onStopped).toHaveBeenCalledTimes(1));
            expect(server.stoppedWith).toEqual([0, 2500]);
            expect(container).not.toHaveTextContent(/is here already/);
        });

        it('goes on with the same film when that question is answered with no', async () => {
            const { onWhole } = await stopTooSoon();
            server.release();
            await question();
            await inDialog('common.actions.cancel');

            await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
            expect(server.calls.slice(-3)).toEqual([
                'POST open',
                'PUT 3',
                'POST complete',
            ]);
        });

        it.each(['yes', 'no'])(
            'asks the same when another film was chosen meanwhile: %s',
            async (answer) => {
                const { choose, container, onWhole } = await stopTooSoon();
                choose(filmFile('b', 1500));
                server.release();
                await question();
                expect(sent('POST open')).toBe(1);

                if (answer === 'yes') {
                    await inDialog('videos_common.upload.stop_confirm');
                    await waitFor(() =>
                        expect(onWhole).toHaveBeenCalledTimes(1),
                    );
                    expect(server.size).toBe(1500);
                } else {
                    await inDialog('common.actions.cancel');
                    expect(container).toHaveTextContent(/2 KB of 2 KB/);
                    expect(server.pieces.size).toBe(2);
                    expect(sent('POST open')).toBe(1);
                }
            },
        );

        it('asks nothing about what a colleague has sent, and says that it goes on', async () => {
            const onStopped = vi.fn();
            const onPromisesNeeded = vi.fn();
            server.next('POST open', 'slow');
            server.next('DELETE film', 'upload_of_somebody_else');
            const { choose } = show({
                film: ofColleague,
                promises: ticked,
                onStopped,
                onPromisesNeeded,
            });
            choose(filmFile('a', 2500));
            await waitFor(() => expect(sent('POST open')).toBe(1));
            await press('forms.file.cancel');
            expect(screen.queryByRole('alertdialog')).toBeNull();
            server.release();

            expect(await screen.findByRole('alert')).toHaveTextContent(
                w('en', 'videos_common.upload.colleague'),
            );
            expect(onPromisesNeeded).toHaveBeenCalledTimes(1);
            expect(onStopped).not.toHaveBeenCalled();
        });

        it('says of another film than the one of a colleague whose it is', async () => {
            await server.has(filmFile('a', 2500), 1);
            const { choose } = show({ film: ofColleague, promises: ticked });
            choose(filmFile('b', 1500));

            expect(await screen.findByRole('alert')).toHaveTextContent(
                w('en', 'videos_common.upload.colleague'),
            );
        });

        it('names the video whose film is on its way, and leads there', async () => {
            await server.has(filmFile('a', 2500), 1);
            server.isOfAnotherVideo = true;
            const { choose, container } = show();
            choose(filmFile('b', 1500));

            expect(await screen.findByRole('alert')).toHaveTextContent(
                w('en', 'videos_common.problem.upload_running'),
            );
            expect(
                screen.getByRole('link', { name: /Salt at home/ }),
            ).toHaveAttribute('href', OTHER_VIDEO.href);
            await expectNoAxeViolations(container);
        });

        it.each(['dead', 503] as const)(
            'a stop the server did not hear of is said again before the next film: %s',
            async (trouble) => {
                server.next('PUT 1', 'silent');
                server.next('DELETE film', trouble);
                const { choose, onWhole } = show();
                choose(filmFile('a', 2500));
                await waitFor(() => expect(server.calls).toContain('PUT 1'));
                await press('forms.file.cancel');
                await waitFor(() => expect(sent('DELETE film')).toBe(1));
                choose(filmFile('b', 1500));

                await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
                expect(sent('DELETE film')).toBe(2);
                expect(server.size).toBe(1500);
            },
        );

        it('was whole already: the page comes fresh and shows it', async () => {
            server.next('PUT 2', 'silent');
            server.next('DELETE film', 'video_state_changed');
            const { choose, onWhole } = show();
            choose(filmFile('a', 2500));
            await waitFor(() => expect(server.calls).toContain('PUT 2'));
            await press('forms.file.cancel');
            await inDialog('videos_common.upload.stop_confirm');

            await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
        });

        it('another film than the one that has begun: the page is asked for its way out', async () => {
            await server.has(filmFile('a', 2500), 1);
            const onOtherFilm = vi.fn();
            const { choose } = show({ onOtherFilm });
            choose(filmFile('b', 2500));

            expect(await screen.findByRole('alert')).toHaveTextContent(
                w('en', 'videos_common.problem.other_film'),
            );
            expect(onOtherFilm).toHaveBeenCalledTimes(1);
        });
    });

    it.each([
        ['list.m3u8', 'not_a_film'],
        ['old.3gp', 'kind_not_taken'],
    ])('refuses %s before anything is sent', async (name, code) => {
        const { choose, container } = show();
        choose(filmFile('a', 100, name));
        expect(await screen.findByRole('alert')).toHaveTextContent(
            w('en', `videos_common.problem.${code}`),
        );
        expect(
            screen.queryByRole('button', { name: w('en', 'forms.file.retry') }),
        ).toBeNull();
        expect(server.calls).toEqual([]);
        await expectNoAxeViolations(container);

        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'forms.file.choose_another'),
            }),
        );
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it.each(['not_a_film', 'kind_not_taken'])(
        'says of nothing that it is here when the server has looked at the file and refused it: %s',
        async (code) => {
            server.next('PUT 1', code);
            const { choose, container } = show();
            choose(filmFile('a', 2500));
            expect(await screen.findByRole('alert')).toHaveTextContent(
                w('en', `videos_common.problem.${code}`),
            );
            expect(container).not.toHaveTextContent(/is here already/);

            // The next film is another one, not "the same again".
            await userEvent.click(
                screen.getByRole('button', {
                    name: w('en', 'forms.file.choose_another'),
                }),
            );
            expect(container).toHaveTextContent(
                w('en', 'videos_common.upload.choose'),
            );
            expect(container).not.toHaveTextContent(
                w('en', 'videos_common.upload.choose_same'),
            );
        },
    );

    it('says that a part is here only when a piece has arrived', () => {
        const empty = film('uploading');
        empty.uploaded = { ...begun.uploaded!, bytes: 0 };
        const { container } = show({ film: empty });
        expect(container).not.toHaveTextContent(/is here already/);
    });

    it('refuses a film that is too large before anything is sent', async () => {
        const { choose } = show({ limits: { ...limits, maxMb: 1 } });
        const file = filmFile('a', 100);
        Object.defineProperty(file, 'size', { value: MB + 1 });
        choose(file);
        expect(await screen.findByRole('alert')).toHaveTextContent(
            /larger than 1 MB/,
        );
        expect(server.calls).toEqual([]);
    });

    it('names the limit also when something before our server refuses the size', async () => {
        server.next('PUT 1', 413);
        const { choose } = show();
        choose(filmFile('a', 100));
        expect(await screen.findByRole('alert')).toHaveTextContent(
            /larger than 2,000 MB/,
        );
    });

    it('says it when the line is gone', async () => {
        server.next('PUT 1', ...Array<string>(20).fill('dead'));
        const { choose } = show();
        choose(filmFile('a', 100));
        expect(
            await screen.findByText(w('en', 'videos_common.upload.no_line')),
        ).toBeInTheDocument();
    });

    it('shows the words of the server and lets the same film try again', async () => {
        server.next('PUT 1', 'sign-in');
        const { choose, onWhole } = show();
        choose(filmFile('a', 100));
        expect(
            await screen.findByText(w('en', 'videos_common.upload.signed_out')),
        ).toBeInTheDocument();
        const door = screen.getByRole('link', {
            name: new RegExp(w('en', 'auth.sign_in_again')),
        });
        expect(door).toHaveAttribute('href', '/console/sign-in');
        expect(door).toHaveAttribute('target', '_blank');
        await userEvent.click(
            screen.getByRole('button', { name: w('en', 'forms.file.retry') }),
        );
        await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
        expect(screen.queryByRole('link')).toBeNull();
    });

    it('stops when the session is over, says so, and goes on after a new sign-in', async () => {
        server.next('PUT 2', 'silent');
        const { choose, onWhole } = show();
        choose(filmFile('a', 2500));
        await waitFor(() => expect(server.calls).toContain('PUT 2'));
        act(() => {
            window.dispatchEvent(new Event(SIGNED_OUT_EVENT));
        });
        expect(
            await screen.findByText(w('en', 'videos_common.upload.signed_out')),
        ).toBeInTheDocument();
        expect(server.calls).not.toContain('PUT 3');

        await userEvent.click(
            screen.getByRole('button', { name: w('en', 'forms.file.retry') }),
        );
        await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
        expect(server.calls.filter((call) => call === 'PUT 1')).toHaveLength(1);
    });

    it('goes on undisturbed when somebody presses "Stay signed in" beside it', async () => {
        // The warning stands there from the first second.
        const session = {
            idleMinutes: 2,
            warnBeforeSeconds: 120 as const,
            keepaliveUrl: '/session/keepalive',
            signOutUrl: '/sign-out',
        };
        server.next('PUT 2', 'slow');
        setPageProps(siteProps('en'));
        const onWhole = vi.fn();
        const { container } = renderKit(
            <>
                <FilmUpload
                    upload={uploadUrls()}
                    limits={limits}
                    film={film('none')}
                    onWhole={onWhole}
                />
                <SessionTimeoutDialog {...session} />
            </>,
        );
        fireEvent.change(
            container.querySelector('input[type="file"]') as Element,
            { target: { files: [filmFile('a', 2500)] } },
        );
        await waitFor(() => expect(server.calls).toContain('PUT 2'));
        fireEvent.click(
            await screen.findByRole('button', {
                name: w('en', 'auth.stay_signed_in'),
            }),
        );
        server.release();

        await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
        expect(server.calls).toEqual([
            'POST open',
            'PUT 1',
            'PUT 2',
            'PUT 3',
            'POST complete',
        ]);
        expect(server.aborted).toEqual([]);
    });

    it('takes no company film before the three promises, except to go on', () => {
        const given = { rights: true, people: false, general: true };
        const promises = { wordingVersion: '2026-12-2', given };
        const { container, unmount } = show({ promises });
        expect(screen.getByRole('button')).toBeDisabled();
        expect(container).toHaveTextContent(
            w('en', 'videos_common.problem.promises_missing'),
        );
        unmount();

        const later = show({ promises, film: begun });
        expect(screen.getByRole('button')).toBeEnabled();
        later.unmount();

        const colleagues = show({ promises, film: ofColleague });
        expect(screen.getByRole('button')).toBeDisabled();
        colleagues.unmount();

        // Nothing has arrived: any film of this size could come now.
        const empty = film('uploading');
        empty.uploaded = { ...begun.uploaded!, bytes: 0 };
        show({ promises, film: empty });
        expect(screen.getByRole('button')).toBeDisabled();
    });

    it.each([
        ['PUT 1', 'upload_ended'],
        ['PUT 1', 'upload_stopped'],
        ['POST open', 'promises_missing'],
        ['POST open', 'wording_changed'],
        ['PUT 1', 'upload_of_somebody_else'],
        ['POST complete', 'upload_of_somebody_else'],
    ])(
        'has the page ask for the promises again after %s %s',
        async (call, code) => {
            const onPromisesNeeded = vi.fn();
            const onWhole = vi.fn();
            const all = { rights: true, people: true, general: true };

            function Page() {
                const [given, setGiven] = useState(all);

                return (
                    <>
                        <FilmUpload
                            upload={uploadUrls()}
                            limits={limits}
                            film={begun}
                            promises={{ wordingVersion: '2026-12-3', given }}
                            onPromisesNeeded={() => {
                                onPromisesNeeded();
                                setGiven({ ...all, rights: false });
                            }}
                            onWhole={onWhole}
                        />
                        <button type="button" onClick={() => setGiven(all)}>
                            tick
                        </button>
                    </>
                );
            }
            server.next(call, code);
            setPageProps(siteProps('en'));
            const { container } = renderKit(<Page />);
            fireEvent.change(
                container.querySelector('input[type="file"]') as Element,
                { target: { files: [filmFile('a', 100)] } },
            );
            expect(await screen.findByRole('alert')).toHaveTextContent(
                w('en', `videos_common.problem.${code}`),
            );
            expect(onPromisesNeeded).toHaveBeenCalledTimes(1);
            // The film waits for the ticks, not the ticks for the film.
            const again = { name: w('en', 'forms.file.retry') };
            expect(screen.queryByRole('button', again)).toBeNull();

            await userEvent.click(screen.getByRole('button', { name: 'tick' }));
            await userEvent.click(screen.getByRole('button', again));
            await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
            expect(onPromisesNeeded).toHaveBeenCalledTimes(1);
        },
    );

    it('asks no doctor for promises when an upload has ended', async () => {
        const onPromisesNeeded = vi.fn();
        server.next('PUT 1', 'upload_ended');
        const { choose } = show({ onPromisesNeeded });
        choose(filmFile('a', 100));
        expect(await screen.findByRole('alert')).toBeInTheDocument();
        expect(onPromisesNeeded).not.toHaveBeenCalled();
        expect(
            screen.getByRole('button', { name: w('en', 'forms.file.retry') }),
        ).toBeEnabled();
    });

    it('leaves nobody without a focus when its buttons change', async () => {
        server.next('PUT 1', 'upload_ended');
        server.next('PUT 2', 'silent');
        const { choose } = show();
        const button = (key: string) =>
            screen.findByRole('button', { name: new RegExp(w('en', key)) });
        (await button('videos_common.upload.choose')).focus();
        choose(filmFile('a', 2500));
        const again = await button('forms.file.retry');
        await waitFor(() => expect(again).toHaveFocus());

        await userEvent.click(again);
        const cancel = await button('forms.file.cancel');
        await waitFor(() => expect(cancel).toHaveFocus());

        await stop();
        const choice = await button('videos_common.upload.choose');
        await waitFor(() => expect(choice).toHaveFocus());
    });

    it('takes the focus from nobody who is somewhere else', async () => {
        const { choose } = show();
        choose(filmFile('a', 100, 'list.m3u8'));
        await screen.findByRole('alert');
        expect(document.body).toHaveFocus();
    });

    it('asks before the page is closed only while a film is on its way', async () => {
        const isAsked = () => {
            const event = new Event('beforeunload', { cancelable: true });
            window.dispatchEvent(event);

            return event.defaultPrevented;
        };
        server.next('PUT 1', 'silent');
        const { choose, unmount } = show();
        expect(isAsked()).toBe(false);
        choose(filmFile('a', 100));
        await waitFor(() => expect(server.calls).toContain('PUT 1'));
        expect(isAsked()).toBe(true);
        unmount();
        expect(isAsked()).toBe(false);
    });

    it('keeps the phone awake while a film is on its way', async () => {
        const release = vi.fn(async () => undefined);
        const request = vi.fn(async () => ({ release }));
        Object.defineProperty(navigator, 'wakeLock', {
            value: { request },
            configurable: true,
        });
        const { choose, onWhole } = show();
        choose(filmFile('a', 2500));
        await waitFor(() => expect(onWhole).toHaveBeenCalled());
        await waitFor(() => expect(release).toHaveBeenCalledTimes(1));
        expect(request).toHaveBeenCalledWith('screen');
        Reflect.deleteProperty(navigator, 'wakeLock');
    });
});
