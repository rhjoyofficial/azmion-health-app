// The approval (plan-WP-23 decision 15; Figma AD-69): what waits on the left, one video on the right with everything the decision
// needs, six ticks before a yes, a note before a no.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import {
    libraryVideoMarked,
    queueRow,
    videoReview,
    videoToReview,
} from '@/kit/test/video-fixtures';
import type { OtherVideo } from '@/types/admin-videos';
import ReviewVideos from './review';

const toast = vi.hoisted(() => ({ success: vi.fn() }));
vi.mock('@/kit/feedback/toast', () => ({ toast }));

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const word = (key: string, values = {}) => w('en', key, values);
const button = (key: string) => screen.getByRole('button', { name: word(key) });
const dialog = () => within(screen.getAllByRole('alertdialog').at(-1)!);
const pressIn = (key: string) =>
    userEvent.click(dialog().getByRole('button', { name: word(key) }));
const heard = () => post.mock.calls.at(-1)![2] as Required<VisitOptions>;
/** The last question lets a double press of the one before go by. */
const pause = () => new Promise((done) => setTimeout(done, 450));
const checks = () => screen.getAllByRole('checkbox');
const allChecked = Object.fromEntries(
    videoToReview().checks.map(({ key }) => [key, true]),
);
const none = {
    data: [],
    meta: { limit: 20, has_more: false, next_cursor: null },
    links: { next: null },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(queueRow().href);
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the approval, %s',
    (_name, look) => {
        it('has words for everything, axe clean', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <ReviewVideos {...videoReview()} />,
                { locale: look.locale },
            );

            expect(container.textContent).not.toMatch(
                /_videos\.|_common\.|null|undefined/,
            );
            await expectNoAxeViolations(container);
        });
    },
);

it('shows the queue with the open one marked, and which was sent before', () => {
    renderKit(<ReviewVideos {...videoReview()} />);
    const queue = within(
        screen.getByRole('list', { name: word('admin_videos.review.queue') }),
    );
    const links = queue.getAllByRole('link');

    expect(links).toHaveLength(2);
    expect(links[0]).toHaveAttribute('href', queueRow().href);
    expect(links[0]).toHaveAttribute('aria-current', 'true');
    expect(queue.getAllByRole('listitem')[0]).toHaveTextContent(
        word('admin_videos.review.again'),
    );
});

it('shows before the decision what speaks against it', () => {
    renderKit(
        <ReviewVideos
            {...videoReview({ open: videoToReview({ isKnownFilm: true }) })}
        />,
    );

    expect(
        screen.getByText(
            word('admin_videos.review.taken_off_by', {
                name: 'Sample Staff',
                date: '10/01/2027',
            }),
        ),
    ).toBeInTheDocument();
    expect(
        screen.getByText('The number for high blood pressure was wrong.'),
    ).toBeInTheDocument();
    expect(
        screen.getByText(word('admin_videos.review.known')),
    ).toBeInTheDocument();
    expect(
        screen.getByText(word('admin_videos.review.no_captions')),
    ).toBeInTheDocument();
    expect(
        screen.getByText(
            word('admin_videos.review.registered_until', {
                date: '30/06/2028',
            }),
        ),
    ).toBeInTheDocument();
});

it('says in a line of its own that staff took this very film off this video, and marks its rounds', () => {
    renderKit(
        <ReviewVideos
            {...videoReview({
                open: videoToReview({
                    takenOffBefore: null,
                    sameFilmTakenOffAt: '2027-01-09T09:00:00Z',
                    rounds: [
                        {
                            decision: 'approved',
                            by: 'Sample Lead',
                            at: '2027-01-10T09:00:00Z',
                            isSameFilm: false,
                            note: null,
                        },
                        {
                            decision: 'sent_back',
                            by: 'Sample Lead',
                            at: '2027-01-08T09:00:00Z',
                            isSameFilm: true,
                            note: 'No source',
                        },
                    ],
                }),
            })}
        />,
    );

    expect(
        screen.getByText(
            word('admin_videos.same_film_here', { date: '09/01/2027' }),
        ),
    ).toBeVisible();
    // That one speaks of other videos.
    expect(screen.queryByText(word('admin_videos.review.known'))).toBeNull();
    const marks = screen.getAllByText(word('admin_videos.round_same_film'));
    expect(marks).toHaveLength(1);
    expect(marks[0]!.closest('li')).toHaveTextContent('No source');
});

it('names before the decision the other videos in which the same film can be watched', () => {
    const { rerender } = renderKit(<ReviewVideos {...videoReview()} />);
    expect(screen.queryByText(word('admin_videos.still_live'))).toBeNull();

    rerender(
        <ReviewVideos
            {...videoReview({
                open: videoToReview({
                    stillLive: [
                        {
                            title: 'Sample: the same again',
                            href: '/admin/videos/c',
                        },
                    ],
                }),
            })}
        />,
    );

    expect(screen.getByText(word('admin_videos.still_live'))).toBeVisible();
    expect(
        screen.getByRole('link', { name: 'Sample: the same again' }),
    ).toHaveAttribute('href', '/admin/videos/c');
});

it('leads to the heading of the video that was opened', () => {
    const { rerender } = renderKit(
        <ReviewVideos {...videoReview({ open: null })} />,
    );
    rerender(<ReviewVideos {...videoReview()} />);

    expect(
        screen.getByRole('heading', { level: 2, name: videoToReview().title }),
    ).toHaveFocus();
});

it('says that a film is closed, and offers only to send it back', () => {
    renderKit(
        <ReviewVideos
            {...videoReview({
                open: videoToReview({ isKnownFilm: true, isClosedFilm: true }),
            })}
        />,
    );

    expect(
        screen.getByText(word('admin_videos.review.closed')),
    ).toBeInTheDocument();
    // One reason, the one that counts.
    expect(screen.queryByText(word('admin_videos.review.known'))).toBeNull();
    expect(
        screen.queryByRole('button', {
            name: word('admin_videos.review.approve'),
        }),
    ).toBeNull();
    expect(
        screen.getByRole('button', {
            name: word('admin_videos.review.send_back'),
        }),
    ).toBeEnabled();
});

describe('approving', () => {
    it('needs every tick, says so and goes to the first that is missing', async () => {
        renderKit(<ReviewVideos {...videoReview()} />);
        expect(checks()).toHaveLength(6);
        await userEvent.click(checks()[0]!);
        await userEvent.click(button('admin_videos.review.approve'));

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText(word('videos_common.problem.checks_missing')),
        ).toBeInTheDocument();
        expect(checks()[1]).toHaveFocus();
        expect(checks()[1]).toBeInvalid();
        expect(checks()[1]).toHaveAccessibleDescription(
            like('en', 'videos_common.problem.checks_missing'),
        );
    });

    it('sends the ticks and the version once, with a key', async () => {
        renderKit(<ReviewVideos {...videoReview()} />);
        for (const box of checks()) {
            await userEvent.click(box);
        }
        await userEvent.dblClick(button('admin_videos.review.approve'));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
            videoToReview().answer,
            {
                decision: 'approved',
                checks: allChecked,
                note: null,
                person_shown: false,
                version: videoToReview().version,
            },
        ]);
        expect(heard().headers['Idempotency-Key']).toMatch(/^[0-9a-f-]{36}$/);
    });

    it('an answer the server knows already leads to what waits', async () => {
        setAdminPage('/admin/videos/review?video=x');
        renderKit(<ReviewVideos {...videoReview()} />);
        for (const box of checks()) {
            await userEvent.click(box);
        }
        await userEvent.click(button('admin_videos.review.approve'));
        act(() => {
            heard().onHttpException({
                status: 303,
                headers: { 'idempotent-replayed': 'true' },
                data: '',
            } as never);
            heard().onFinish({} as never);
        });

        const there = visit.mock.calls.at(-1)!;
        expect(there[0]).toBe('/admin/videos/review');
        expect(there[1]).not.toHaveProperty('preserveState', true);
    });

    it('starts without ticks when the video that comes back is another version', async () => {
        const { rerender } = renderKit(<ReviewVideos {...videoReview()} />);
        await userEvent.click(checks()[0]!);
        rerender(
            <ReviewVideos
                {...videoReview({ open: videoToReview({ version: 'W/"9"' }) })}
            />,
        );

        expect(checks()[0]).not.toBeChecked();
    });
});

describe('sending back', () => {
    it('needs a note the doctor reads, and sends the ticks as they are', async () => {
        renderKit(<ReviewVideos {...videoReview()} />);
        await userEvent.click(checks()[0]!);
        await userEvent.click(button('admin_videos.review.send_back'));
        expect(
            dialog().getByText(word('videos_common.doctor_reads')),
        ).toBeInTheDocument();
        await pressIn('admin_videos.review.send_back');
        expect(post).not.toHaveBeenCalled();
        expect(dialog().getByRole('textbox')).toHaveAccessibleDescription(
            like('en', 'videos_common.problem.note_missing'),
        );
        await userEvent.type(dialog().getByRole('textbox'), 'Minute two');
        await pressIn('admin_videos.review.send_back');

        expect(post.mock.calls[0]![1]).toEqual({
            decision: 'sent_back',
            checks: {
                ...Object.fromEntries(
                    Object.keys(allChecked).map((key) => [key, false]),
                ),
                watched: true,
            },
            note: 'Minute two',
            person_shown: false,
            version: videoToReview().version,
        });
    });

    it('asks once more when a person is shown', async () => {
        renderKit(<ReviewVideos {...videoReview()} />);
        await userEvent.click(button('admin_videos.review.send_back'));
        await userEvent.type(dialog().getByRole('textbox'), 'A face');
        await userEvent.click(dialog().getByRole('checkbox'));
        await pressIn('admin_videos.review.send_back');
        expect(post).not.toHaveBeenCalled();
        await new Promise((done) => setTimeout(done, 450));
        await pressIn('admin_videos.sure_confirm');

        expect(post.mock.calls[0]![1]).toMatchObject({ person_shown: true });
    });

    describe('after the mark', () => {
        const marked = async () => {
            renderKit(<ReviewVideos {...videoReview()} />);
            await userEvent.click(button('admin_videos.review.send_back'));
            await userEvent.type(dialog().getByRole('textbox'), 'Not this one');
            await userEvent.click(
                dialog().getByRole('checkbox', {
                    name: word('videos_common.person_shown'),
                }),
            );
            await pressIn('admin_videos.review.send_back');
            await pause();
            await pressIn('admin_videos.sure_confirm');
        };
        const pageOf = (stillLive: OtherVideo[]) =>
            ({
                component: 'admin/videos/show',
                props: {
                    ...libraryVideoMarked(),
                    personShown: {
                        ...libraryVideoMarked().personShown,
                        stillLive,
                    },
                },
            }) as never;

        it('does not say that nobody can play the film while another video still has it', async () => {
            await marked();
            act(() =>
                heard().onSuccess(
                    pageOf([{ title: 'Twin', href: '/admin/videos/c' }]),
                ),
            );

            expect(toast.success.mock.calls).toEqual([
                [word('admin_videos.person_shown_twin')],
            ]);
        });

        it('says it when no other video has it', async () => {
            await marked();
            act(() => heard().onSuccess(pageOf([])));

            expect(toast.success.mock.calls).toEqual([
                [word('videos_common.person_shown_done')],
            ]);
        });

        it('an answer that got lost and is known already leads to the page of the video', async () => {
            await marked();
            act(() => {
                heard().onHttpException({
                    headers: { 'Idempotent-Replayed': 'true' },
                    data: '',
                } as never);
                heard().onFinish({} as never);
            });

            expect(visit.mock.calls.at(-1)![0]).toBe(videoToReview().page);
        });
    });

    it('says what the server refused where the reader is', async () => {
        renderKit(<ReviewVideos {...videoReview()} />);
        await userEvent.click(button('admin_videos.review.send_back'));
        await userEvent.type(dialog().getByRole('textbox'), 'Minute two');
        await pressIn('admin_videos.review.send_back');
        act(() => {
            heard().onError({ form: 'This video was already decided.' });
            heard().onFinish({} as never);
        });

        expect(dialog().getByRole('alert')).toHaveTextContent(
            'This video was already decided.',
        );
    });
});

it('an own video is for somebody else to decide: no ticks and no buttons', () => {
    renderKit(
        <ReviewVideos
            {...videoReview({ open: videoToReview({ answer: null }) })}
        />,
    );

    expect(
        screen.getByText(word('videos_common.problem.own_video')),
    ).toBeInTheDocument();
    expect(screen.queryAllByRole('checkbox')).toEqual([]);
    expect(
        screen.queryByRole('button', {
            name: word('admin_videos.review.approve'),
        }),
    ).toBeNull();
});

it('says that a video does not wait any more, with a way back', () => {
    renderKit(<ReviewVideos {...videoReview({ open: null })} />);

    expect(
        screen.getByText(word('admin_videos.review.gone')),
    ).toBeInTheDocument();
    expect(
        screen.getByRole('link', {
            name: word('admin_videos.review.queue_back'),
        }),
    ).toHaveAttribute('href', '/admin/videos/review');
});

it('asks to choose one while none is open, and says when nothing waits', () => {
    setAdminPage('/admin/videos/review');
    const { rerender } = renderKit(
        <ReviewVideos {...videoReview({ open: null })} />,
    );
    expect(
        screen.getByText(word('admin_videos.review.choose')),
    ).toBeInTheDocument();
    rerender(<ReviewVideos queue={none} open={null} />);

    expect(
        screen.getByText(word('admin_videos.review.empty')),
    ).toBeInTheDocument();
    expect(screen.queryByText(word('admin_videos.review.choose'))).toBeNull();
});
