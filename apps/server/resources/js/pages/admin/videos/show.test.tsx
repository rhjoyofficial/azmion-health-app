// One video as the staff see it (plan-WP-23, 23a; Figma AD-68), for every kind of reader: a company video with its forms, a doctor's
// video before and after it was sent, what hangs, and the mark that removes a film for good.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { FilmUploadProps } from '@/kit/media/film-upload';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import {
    film,
    libraryRow,
    libraryVideo,
    libraryVideoForEditor,
    libraryVideoMarked,
    libraryVideoNotSent,
    libraryVideoOwn,
    myVideo,
    uploadUrls,
} from '@/kit/test/video-fixtures';
import type { LibraryVideoPageProps } from '@/types/admin-videos';
import ShowVideo from './show';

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

const toast = vi.hoisted(() => ({ success: vi.fn() }));
vi.mock('@/kit/feedback/toast', () => ({ toast }));

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const word = (key: string, values = {}) => w('en', key, values);
const main = () => within(screen.getByRole('main'));
const press = (key: string) =>
    userEvent.click(main().getByRole('button', { name: word(key) }));
/** The dialog that is on top. */
const dialog = () => within(screen.getAllByRole('alertdialog').at(-1)!);
const pressIn = (key: string) =>
    userEvent.click(dialog().getByRole('button', { name: word(key) }));
/** The last question lets a double press of the one before go by. */
const pause = () => new Promise((done) => setTimeout(done, 450));
const heard = () => post.mock.calls.at(-1)![2] as Required<VisitOptions>;

const doctors = libraryVideo({
    publisher: libraryRow().publisher,
    text: myVideo().text,
    topics: [],
    submittedAt: '2027-01-13T04:00:00Z',
    rounds: [
        {
            decision: 'approved',
            by: 'Sample Lead',
            at: '2027-01-14T09:00:00Z',
            isSameFilm: false,
            note: null,
        },
        {
            decision: 'sent_back',
            by: 'Sample Lead',
            at: '2027-01-12T09:00:00Z',
            isSameFilm: false,
            note: 'The sound is too low.',
        },
    ],
    actions: {
        ...libraryVideo().actions,
        save: null,
        cover: null,
        captions: null,
    },
});
const draft = libraryVideo({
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
});
const readers: [string, LibraryVideoPageProps][] = [
    ['a company video that can be seen', libraryVideo()],
    ['a company video without a film', draft],
    ['a doctor’s video that can be seen', doctors],
    ['a doctor’s video that was not sent', libraryVideoNotSent()],
    [
        'a content editor and a video that was taken off',
        libraryVideoForEditor(),
    ],
    ['the doctor of the video, who is staff too', libraryVideoOwn()],
    ['a marked video', libraryVideoMarked()],
];

beforeEach(() => {
    vi.clearAllMocks();
    field.mounts = 0;
    field.props = undefined;
    setAdminPage('/admin/videos/x');
});

describe.each(readers)('%s', (_reader, props) => {
    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'has words for everything, axe clean: %s',
        async (_name, look) => {
            applyTheme(look.theme);
            const { container } = renderKit(<ShowVideo {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getAllByText(
                    w(
                        look.locale,
                        props.state === 'draft'
                            ? 'admin_videos.state.company_draft'
                            : `admin_videos.state.${props.state}`,
                    ),
                )[0],
            ).toBeInTheDocument();
            expect(container.textContent).not.toMatch(
                /_videos\.|_common\.|null|undefined/,
            );
            await expectNoAxeViolations(container);
        },
    );
});

describe('a video a doctor has not sent', () => {
    it('is whose it is, why the film failed and "Try again", and nothing about what is in it', async () => {
        renderKit(<ShowVideo {...libraryVideoNotSent()} />);

        expect(
            screen.getByText(word('admin_videos.not_sent')),
        ).toBeInTheDocument();
        expect(screen.getByText('Dr. Sample Rahman')).toBeInTheDocument();
        expect(screen.getByText('The film is damaged.')).toBeInTheDocument();
        expect(
            screen.queryByRole('heading', {
                name: word('videos_common.form.text'),
            }),
        ).toBeNull();
        await press('admin_videos.try_again');

        expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
            libraryVideoNotSent().actions.tryAgain,
            {},
        ]);
    });

    it('says once that it is tried again', async () => {
        renderKit(<ShowVideo {...libraryVideoNotSent()} />);
        await press('admin_videos.try_again');
        act(() => {
            const heard = post.mock.calls[0]![2] as Required<VisitOptions>;
            heard.onSuccess({ props: {} } as never);
            heard.onFinish({} as never);
        });

        expect(toast.success.mock.calls).toEqual([
            [word('videos_common.tried_again_done')],
        ]);
    });

    it('has that it was not sent as its heading, whatever became of the film', () => {
        renderKit(<ShowVideo {...libraryVideoNotSent()} />);

        expect(
            screen.getByRole('heading', { name: 'Not sent by the doctor yet' }),
        ).toBeInTheDocument();
        expect(
            screen.getByText('The film could not be prepared'),
        ).toBeInTheDocument();
    });

    it('says that the film is on its way while the doctor sends it', () => {
        renderKit(
            <ShowVideo
                {...libraryVideoNotSent({
                    state: 'draft',
                    film: film('uploading'),
                    failedBecauseForStaff: null,
                })}
            />,
        );

        expect(
            screen.getByText(word('videos_common.form.film_uploading')),
        ).toBeInTheDocument();
    });

    it('never asks the staff to watch and send it', () => {
        renderKit(
            <ShowVideo
                {...libraryVideoNotSent({
                    state: 'ready',
                    film: film(),
                    failedBecauseForStaff: null,
                })}
            />,
        );

        expect(screen.getAllByText('Not sent by the doctor yet')).toHaveLength(
            2,
        );
        expect(
            screen.queryByText(word('videos_common.state.ready')),
        ).toBeNull();
    });

    it('says when it is the turn of the doctor', () => {
        renderKit(
            <ShowVideo
                {...libraryVideoNotSent({
                    state: 'ready',
                    film: film(),
                    failedBecauseForStaff: null,
                })}
            />,
        );

        expect(
            screen.getByText(word('admin_videos.doctors_turn')),
        ).toBeInTheDocument();
    });
});

describe('work that hangs', () => {
    const stuck = libraryVideo({
        state: 'processing',
        film: { ...film('preparing'), isSlow: true },
        stuck: { minutes: 95, attempt: 2 },
        preview: null,
        actions: { ...libraryVideo().actions, giveUp: '/admin/videos/x/run' },
    });

    it('says how long and which try, and is stopped after one more question', async () => {
        renderKit(<ShowVideo {...stuck} />);

        expect(
            screen.getByText(word('admin_videos.stuck', { minutes: 95 })),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                word('admin_videos.stuck_text', { attempt: 2, max: 3 }),
            ),
        ).toBeInTheDocument();
        await press('admin_videos.give_up');
        expect(post).not.toHaveBeenCalled();
        await pressIn('admin_videos.give_up');

        expect(post.mock.calls[0]![0]).toBe('/admin/videos/x/run');
    });
});

describe('a company video', () => {
    it('is saved with its version', async () => {
        renderKit(<ShowVideo {...libraryVideo()} />);
        await userEvent.type(
            screen.getByRole('textbox', {
                name: like('en', 'videos_common.form.title'),
            }),
            '!',
        );
        await press('videos_common.form.save');

        expect(visit.mock.calls[0]![0]).toBe(libraryVideo().actions.save);
        expect(visit.mock.calls[0]![1]).toMatchObject({
            method: 'patch',
            data: {
                title: 'Sample: washing hands!',
                version: libraryVideo().version,
            },
        });
    });

    it('takes a film only with the three statements, and says that it can be seen at once', async () => {
        renderKit(<ShowVideo {...draft} />);

        expect(
            screen.getByText(word('admin_videos.at_once')),
        ).toBeInTheDocument();
        expect(field.props!.promises).toEqual({
            wordingVersion: '2026-12-3',
            given: { rights: false, people: false, general: false },
        });
        await userEvent.click(
            screen.getByRole('checkbox', {
                name: draft.actions.promises!.items[0]!.text,
            }),
        );
        expect(field.props!.promises!.given).toEqual({
            rights: true,
            people: false,
            general: false,
        });
    });

    it('is taken off with a reason that no doctor reads, and shown again', async () => {
        const { rerender } = renderKit(<ShowVideo {...libraryVideo()} />);
        await press('admin_videos.unpublish');
        expect(
            dialog().queryByText(word('videos_common.doctor_reads')),
        ).toBeNull();
        await userEvent.type(dialog().getByRole('textbox'), 'Out of date');
        await pressIn('admin_videos.unpublish');

        expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
            libraryVideo().actions.unpublish,
            { reason: 'Out of date', person_shown: false },
        ]);
        act(() => {
            heard().onSuccess({ props: {} } as never);
            heard().onFinish({} as never);
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();

        rerender(
            <ShowVideo
                {...libraryVideo({
                    state: 'unpublished',
                    actions: {
                        ...libraryVideo().actions,
                        unpublish: null,
                        publishAgain: '/admin/videos/x/publish-again',
                    },
                })}
            />,
        );
        await press('admin_videos.publish_again');
        expect(post.mock.calls[1]![0]).toBe('/admin/videos/x/publish-again');
        act(() => {
            heard().onSuccess({ props: {} } as never);
            heard().onFinish({} as never);
        });
        // Taking it off took it off the website too, and nothing puts it back there by itself.
        expect(toast.success.mock.calls.at(-1)).toEqual([
            expect.stringMatching(/can see the video again.*public website/),
        ]);
    });
});

describe('the three statements count for one film and one wording', () => {
    const items = draft.actions.promises!.items;
    const none = { rights: false, people: false, general: false };
    const all = { rights: true, people: true, general: true };
    const at = (
        state: Parameters<typeof film>[0],
        actions: Partial<LibraryVideoPageProps['actions']> = {},
    ): LibraryVideoPageProps => ({
        ...draft,
        film: film(state),
        actions: { ...draft.actions, ...actions },
    });
    const ticked = async (props: LibraryVideoPageProps) => {
        const page = renderKit(<ShowVideo {...props} />);

        for (const { text } of items) {
            await userEvent.click(screen.getByRole('checkbox', { name: text }));
        }
        expect(field.props!.promises!.given).toEqual(all);

        return page;
    };
    const expectEmpty = () => {
        expect(field.props!.promises!.given).toEqual(none);

        for (const { text } of items) {
            expect(
                screen.getByRole('checkbox', { name: text }),
            ).not.toBeChecked();
        }
    };

    it('another film begins with empty ticks', async () => {
        const anotherFilm = '/admin/videos/x/another-film';
        const { rerender } = await ticked(at('none'));
        rerender(<ShowVideo {...at('uploading', { anotherFilm })} />);
        await press('videos_common.form.another');
        await pressIn('videos_common.form.another_confirm');
        expect(post.mock.calls[0]![0]).toBe(anotherFilm);
        rerender(<ShowVideo {...at('none')} />);

        expectEmpty();
    });

    it('a film that failed leaves no tick for the next one', async () => {
        const { rerender } = await ticked(at('none'));
        rerender(<ShowVideo {...at('failed')} />);

        expectEmpty();
    });

    it('nor does a film that failed before this page saw it on its way', async () => {
        await ticked(at('failed'));
        act(() => field.props!.onWhole());

        expectEmpty();
    });

    it('new words begin with empty ticks', async () => {
        const { rerender } = await ticked(at('none'));
        rerender(
            <ShowVideo
                {...at('none', {
                    promises: { wordingVersion: '2027-02-1', items },
                })}
            />,
        );

        expectEmpty();
        expect(field.props!.promises!.wordingVersion).toBe('2027-02-1');
    });

    it('coming back with Back begins with empty ticks, also when the browser kept the whole page', async () => {
        const { unmount } = await ticked(at('none'));
        act(() => {
            window.dispatchEvent(
                Object.assign(new Event('pageshow'), { persisted: true }),
            );
        });
        expectEmpty();

        unmount();
        renderKit(<ShowVideo {...at('none')} />);
        expectEmpty();
    });

    it('an upload that ended elsewhere is forgotten by the field too', async () => {
        const { rerender } = renderKit(<ShowVideo {...at('uploading')} />);
        const before = field.mounts;
        rerender(<ShowVideo {...at('none')} />);

        expect(field.mounts).toBe(before + 1);
        expectEmpty();
    });

    it('an upload that must be promised again shows the empty ticks, and the page comes fresh', async () => {
        renderKit(<ShowVideo {...at('uploading')} />);
        const [first] = items;
        expect(
            screen.queryByRole('checkbox', { name: first!.text }),
        ).toBeNull();
        act(() => field.props!.onPromisesNeeded!());

        expectEmpty();
        expect(reload).toHaveBeenCalledTimes(1);
        // What is given then stays given while the page comes.
        await userEvent.click(
            screen.getByRole('checkbox', { name: first!.text }),
        );
        expect(field.props!.promises!.given).toEqual({ ...none, rights: true });
    });

    it('a field that says itself why it stopped stays, with its words, when the fresh page comes', () => {
        const { rerender } = renderKit(<ShowVideo {...at('uploading')} />);
        act(() => field.props!.onPromisesNeeded!());
        rerender(<ShowVideo {...at('none')} />);

        expect(field.mounts).toBe(1);
        expectEmpty();
    });

    it('an upload of a colleague asks for the ticks: whoever gives them takes it over', () => {
        renderKit(
            <ShowVideo
                {...at('uploading')}
                film={{
                    ...film('uploading'),
                    uploaded: { ...film('uploading').uploaded!, isOwn: false },
                }}
            />,
        );

        expectEmpty();
    });

    it('an upload that is open without a byte asks for the ticks', () => {
        renderKit(
            <ShowVideo
                {...at('uploading')}
                film={{
                    ...film('uploading'),
                    uploaded: { ...film('uploading').uploaded!, bytes: 0 },
                }}
            />,
        );

        expectEmpty();
    });

    it('saved text keeps the ticks: it is the same film and the same words', async () => {
        const { rerender } = await ticked(at('none'));
        rerender(<ShowVideo {...at('none')} version={'W/"new"'} />);

        expect(field.props!.promises!.given).toEqual(all);
        expect(field.mounts).toBe(1);
    });
});

describe('taking a doctor’s video off', () => {
    const open = async () => {
        renderKit(<ShowVideo {...doctors} />);
        await press('admin_videos.unpublish');
    };

    it('says that the doctor reads the reason, and wants at least five letters', async () => {
        await open();

        expect(
            dialog().getByText(word('videos_common.doctor_reads')),
        ).toBeInTheDocument();
        await userEvent.type(dialog().getByRole('textbox'), 'no');
        await pressIn('admin_videos.unpublish');
        expect(post).not.toHaveBeenCalled();
        expect(dialog().getByRole('textbox')).toHaveAccessibleDescription(
            like('en', 'admin_videos.reason_error', { min: 5, max: 500 }),
        );
        expect(dialog().getByRole('textbox')).toHaveFocus();
    });

    it('asks once more before the film is removed for good; "Back" keeps the text', async () => {
        await open();
        await userEvent.type(dialog().getByRole('textbox'), 'A face is seen');
        await userEvent.click(dialog().getByRole('checkbox'));
        await pressIn('admin_videos.unpublish');

        expect(post).not.toHaveBeenCalled();
        expect(
            dialog().getByText(word('admin_videos.sure_text')),
        ).toBeInTheDocument();
        expect(
            dialog().getByRole('button', {
                name: word('admin_videos.sure_back'),
            }),
        ).toHaveFocus();
        await pressIn('admin_videos.sure_back');
        expect(dialog().getByRole('textbox')).toHaveValue('A face is seen');

        await pressIn('admin_videos.unpublish');
        await pause();
        await pressIn('admin_videos.sure_confirm');
        expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
            doctors.actions.unpublish,
            { reason: 'A face is seen', person_shown: true },
        ]);
    });

    it.each([
        ['another video still has the film', 'admin_videos.person_shown_twin'],
        ['nobody can play it', 'videos_common.person_shown_done'],
    ])('says after the mark what is true: %s', async (_name, said) => {
        await open();
        await userEvent.type(dialog().getByRole('textbox'), 'A face is seen');
        await userEvent.click(dialog().getByRole('checkbox'));
        await pressIn('admin_videos.unpublish');
        await pause();
        await pressIn('admin_videos.sure_confirm');
        const { personShown, ...marked } = libraryVideoMarked();
        const stillLive = said.startsWith('admin_videos')
            ? [{ title: 'Twin', href: '/admin/videos/c' }]
            : [];
        act(() =>
            heard().onSuccess({
                component: 'admin/videos/show',
                props: {
                    ...marked,
                    personShown: { ...personShown, stillLive },
                },
            } as never),
        );

        expect(toast.success.mock.calls).toEqual([[word(said)]]);
    });

    it('a double press on the first question does not answer the last one', async () => {
        await open();
        await userEvent.type(dialog().getByRole('textbox'), 'A face is seen');
        await userEvent.click(dialog().getByRole('checkbox'));
        await pressIn('admin_videos.unpublish');
        await pressIn('admin_videos.sure_confirm');

        expect(post).not.toHaveBeenCalled();
    });
});

it('marks a video that is off already, with a reason, the version and one more question', async () => {
    const props = libraryVideoOwn();
    renderKit(<ShowVideo {...props} />);
    await press('admin_videos.mark');
    expect(dialog().queryByRole('checkbox')).toBeNull();
    await userEvent.type(dialog().getByRole('textbox'), 'A face is seen');
    await pressIn('admin_videos.mark');
    await pause();
    await pressIn('admin_videos.sure_confirm');

    expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
        props.actions.markPersonShown,
        { reason: 'A face is seen', version: props.version },
    ]);
});

describe('the very same film under another title', () => {
    it('says when staff took it off this video before', () => {
        const { rerender } = renderKit(<ShowVideo {...libraryVideo()} />);
        const line = word('admin_videos.same_film_here', {
            date: '09/01/2027',
        });
        expect(screen.queryByText(line)).toBeNull();

        rerender(
            <ShowVideo
                {...libraryVideo({
                    sameFilmTakenOffAt: '2027-01-09T09:00:00Z',
                })}
            />,
        );
        expect(screen.getByText(line)).toBeVisible();
    });

    it('names what happened to it, and leads there; a title that is the doctor’s own is not said', () => {
        renderKit(
            <ShowVideo
                {...libraryVideo({
                    sameFilm: [
                        {
                            what: 'taken_off',
                            title: 'Sample: old advice',
                            href: '/admin/videos/a',
                        },
                        {
                            what: 'sent_back',
                            title: null,
                            href: '/admin/videos/b',
                        },
                    ],
                })}
            />,
        );

        expect(
            screen.getByText(word('admin_videos.same_film')),
        ).toBeInTheDocument();
        expect(
            screen.getByText(word('admin_videos.same_film.taken_off')),
        ).toBeInTheDocument();
        expect(
            screen.getByText(word('admin_videos.same_film.sent_back')),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Sample: old advice' }),
        ).toHaveAttribute('href', '/admin/videos/a');
        expect(
            screen.getByRole('link', {
                name: word('admin_videos.same_film.no_title'),
            }),
        ).toHaveAttribute('href', '/admin/videos/b');
    });

    it('is listed after the mark while it can still be seen', async () => {
        const marked = libraryVideoMarked();
        const { container, rerender } = renderKit(<ShowVideo {...marked} />);
        expect(screen.queryByText(word('admin_videos.still_live'))).toBeNull();

        rerender(
            <ShowVideo
                {...marked}
                personShown={{
                    ...marked.personShown!,
                    stillLive: [
                        {
                            title: 'Sample: the same again',
                            href: '/admin/videos/c',
                        },
                    ],
                }}
            />,
        );

        expect(
            screen.getByText(word('admin_videos.still_live')),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Sample: the same again' }),
        ).toHaveAttribute('href', '/admin/videos/c');
        await expectNoAxeViolations(container);
    });
});

describe('who reads what', () => {
    it('whoever does not decide reads that the reason is not for them', () => {
        renderKit(<ShowVideo {...libraryVideoForEditor()} />);

        expect(
            screen.getByText(
                word('admin_videos.taken_off_by', {
                    name: 'Sample Staff',
                    date: '15/01/2027',
                }),
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(word('admin_videos.reason_hidden')),
        ).toBeInTheDocument();
        expect(
            screen.getByText(word('admin_videos.no_preview')),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('heading', {
                name: word('admin_videos.rounds'),
            }),
        ).toBeNull();
    });

    it('on an own video no name of a colleague stands, and no empty place for one', () => {
        renderKit(<ShowVideo {...libraryVideoOwn()} />);

        expect(
            screen.getByText(
                word('admin_videos.taken_off', { date: '15/01/2027' }),
            ),
        ).toBeInTheDocument();
        expect(screen.getByText('14/01/2027')).toBeInTheDocument();
    });

    it('whoever decides reads every round with its note', () => {
        renderKit(<ShowVideo {...doctors} />);

        expect(screen.getByText('Sample Lead, 12/01/2027')).toBeInTheDocument();
        expect(screen.getByText('The sound is too low.')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: word('admin_videos.history') }),
        ).toHaveAttribute('href', doctors.actions.history);
    });
});
