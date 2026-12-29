// The list of the doctor's own videos (plan-WP-23, 23a; Figma DC-33): what stands in a row, the filter, why there is no "New video",
// and the form of a new one with its key, a double press and an answer that never came.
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
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import {
    PRESSURE,
    myVideoRow,
    myVideos,
    newVideo,
} from '@/kit/test/video-fixtures';
import MyVideos from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const word = (key: string, values = {}) => w('en', key, values);
const button = (key: string) => screen.getByRole('button', { name: word(key) });
const options = () => post.mock.calls.at(-1)![2] as Required<VisitOptions>;
const none = {
    data: [],
    meta: { limit: 20, has_more: false, next_cursor: null },
    links: { next: null },
};

/** As on a phone: the table draws its rows as cards. */
const onPhone = () =>
    vi.stubGlobal(
        'matchMedia',
        (query: string) =>
            ({
                matches: query.includes('max-width'),
                media: query,
                addEventListener: () => undefined,
                removeEventListener: () => undefined,
            }) as unknown as MediaQueryList,
    );

afterEach(() => {
    vi.unstubAllGlobals();
});

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/console/videos');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'my videos, %s',
    (_name, look) => {
        it('says in words where every video stands, axe clean', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<MyVideos {...myVideos()} />, {
                locale: look.locale,
            });

            expect(
                screen.getByText(w(look.locale, 'videos_common.state.draft'), {
                    selector: 'td *',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByText(PRESSURE.name[look.locale], {
                    exact: false,
                    selector: 'td span',
                }),
            ).toBeInTheDocument();
            expect(container.textContent).not.toMatch(/_videos\.|_common\./);
            await expectNoAxeViolations(container);
        });
    },
);

it('leads to the page of a video, with its length, its views and its last change', () => {
    renderKit(<MyVideos {...myVideos()} />);
    const row = screen
        .getByRole('link', { name: myVideoRow().title })
        .closest('tr')!;

    expect(
        within(row).getByRole('link', { name: myVideoRow().title }),
    ).toHaveAttribute('href', myVideoRow().href);
    expect(row).toHaveTextContent('Blood pressure · Bangla · 3:04');
    expect(row).toHaveTextContent('412');
    expect(row).toHaveTextContent('14/01/2027');
});

it('has a filter for the state and no search: a title never goes into the address', () => {
    renderKit(<MyVideos {...myVideos()} />);
    const filter = screen.getByRole('combobox', {
        name: word('console_videos.column.state'),
    });

    expect(within(filter).getAllByRole('option')).toHaveLength(9);
    expect(screen.queryByRole('searchbox')).toBeNull();
});

describe('the views of a video that was never published', () => {
    it('in the table: a mark, and "not published yet" for whoever listens', () => {
        renderKit(<MyVideos {...myVideos()} />);
        const [first, last] = [
            screen.getAllByRole('row')[1]!,
            screen.getAllByRole('row').at(-1)!,
        ];

        expect(
            within(first).getByRole('cell', {
                name: word('videos_common.form.views_none'),
            }),
        ).toBeInTheDocument();
        expect(
            within(last).queryByText(word('videos_common.form.views_none')),
        ).toBeNull();
        expect(within(last).getByRole('cell', { name: '412' })).toBeVisible();
    });

    it('on a phone: no line at all', () => {
        onPhone();
        renderKit(<MyVideos {...myVideos()} />);
        const cards = within(screen.getByRole('main'))
            .getAllByRole('listitem')
            .filter((card) => card.querySelector('dl') !== null);
        const views = word('console_videos.column.views');

        expect(within(cards[0]!).queryByText(views)).toBeNull();
        expect(within(cards.at(-1)!).getByText(views)).toBeInTheDocument();
        expect(within(cards.at(-1)!).getByText('412')).toBeInTheDocument();
    });
});

it('says what to do when there is no video yet', () => {
    renderKit(<MyVideos {...myVideos({ videos: none })} />);

    expect(
        screen.getByText(word('console_videos.empty.title')),
    ).toBeInTheDocument();
});

describe('why there is no "New video"', () => {
    it('the work is paused', () => {
        renderKit(
            <MyVideos {...myVideos({ isSuspended: true, create: null })} />,
        );

        expect(
            screen.getByText(word('videos_common.problem.doctor_suspended')),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: word('console_videos.new') }),
        ).toBeNull();
    });

    it('too many are not sent yet', () => {
        renderKit(
            <MyVideos
                {...myVideos({ create: null, unfinished: { now: 3, max: 3 } })}
            />,
        );

        expect(
            screen.getByText(word('videos_common.problem.too_many_unfinished')),
        ).toBeInTheDocument();
        expect(
            screen.queryByText(word('videos_common.problem.doctor_suspended')),
        ).toBeNull();
    });

    it('says how many places are taken while there is one', () => {
        renderKit(<MyVideos {...myVideos()} />);

        expect(
            screen.getByText(
                word('console_videos.unfinished', { now: 1, max: 3 }),
            ),
        ).toBeInTheDocument();
    });
});

describe('a new video', () => {
    const open = async () => {
        const user = userEvent.setup();
        renderKit(<MyVideos {...myVideos()} />);
        await user.click(button('console_videos.new'));

        return user;
    };
    const fill = async (user: ReturnType<typeof userEvent.setup>) => {
        await user.type(
            screen.getByLabelText(like('en', 'videos_common.form.title')),
            ' How to sleep well ',
        );
        await user.selectOptions(
            screen.getByLabelText(like('en', 'videos_common.form.topic')),
            PRESSURE.id,
        );
    };

    it('says what the film may be before anything is typed', async () => {
        await open();

        expect(
            screen.getByText(
                word('videos_common.form.create_next', {
                    mb: '2,000',
                    minutes: 15,
                }),
            ),
        ).toBeInTheDocument();
    });

    it('is not sent without a title and a topic, and the focus goes to the first field', async () => {
        const user = await open();
        await user.click(button('videos_common.form.create'));

        expect(post).not.toHaveBeenCalled();
        const title = screen.getByLabelText(
            like('en', 'videos_common.form.title'),
        );
        expect(title).toHaveFocus();
        expect(title).toHaveAccessibleDescription(
            like('en', 'videos_common.form.title_error', { min: 3, max: 120 }),
        );
        expect(
            screen.getByText(word('videos_common.form.topic_error')),
        ).toBeInTheDocument();
    });

    it('goes to the server once with a key of its own, however often it is pressed', async () => {
        const user = await open();
        await fill(user);
        await user.dblClick(button('videos_common.form.create'));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
            newVideo().url,
            {
                title: 'How to sleep well',
                description: null,
                topic_id: PRESSURE.id,
                language: 'bn',
                has_speech: true,
            },
        ]);
        expect(options().headers['Idempotency-Key']).toMatch(/^[0-9a-f-]{36}$/);
    });

    it('keeps the typing and says so when no answer came; the next press has the same key and leads to the list', async () => {
        const user = await open();
        await fill(user);
        await user.click(button('videos_common.form.create'));
        const first = options().headers['Idempotency-Key'];
        act(() => {
            expect(options().onNetworkError(new Error('gone'))).toBe(false);
            options().onFinish({} as never);
        });

        expect(screen.getByRole('alert')).toHaveTextContent(
            word('videos_common.form.no_answer_new'),
        );
        expect(
            screen.getByLabelText(like('en', 'videos_common.form.title')),
        ).toHaveValue(' How to sleep well ');
        await user.click(button('videos_common.form.create'));
        expect(post).toHaveBeenCalledTimes(2);
        expect(options().headers['Idempotency-Key']).toBe(first);
        act(() => {
            options().onHttpException({
                status: 303,
                headers: { 'idempotent-replayed': 'true' },
                data: '',
            } as never);
            options().onFinish({} as never);
        });

        const there = visit.mock.calls.at(-1)!;
        expect(there[0]).toBe('/console/videos');
        expect(there[1]).not.toHaveProperty('preserveState', true);
    });

    it('with another title it is another video, with a key of its own', async () => {
        const user = await open();
        await fill(user);
        await user.click(button('videos_common.form.create'));
        const first = options().headers['Idempotency-Key'];
        act(() => {
            options().onNetworkError(new Error('gone'));
            options().onFinish({} as never);
        });
        await user.type(
            screen.getByLabelText(like('en', 'videos_common.form.title')),
            'and long',
        );
        await user.click(button('videos_common.form.create'));

        expect(options().headers['Idempotency-Key']).not.toBe(first);
    });

    it('stays open with what was typed when the limit was reached in another tab meanwhile', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<MyVideos {...myVideos()} />);
        await user.click(button('console_videos.new'));
        await fill(user);
        await user.click(button('videos_common.form.create'));
        const words = word('videos_common.problem.too_many_unfinished');
        // The page comes back without the door to a new video.
        rerender(
            <MyVideos
                {...myVideos({ create: null, unfinished: { now: 3, max: 3 } })}
            />,
        );
        act(() => {
            options().onError({ form: words });
            options().onFinish({} as never);
        });

        const sheet = within(screen.getByRole('dialog'));
        expect(sheet.getByRole('alert')).toHaveTextContent(words);
        expect(
            sheet.getByLabelText(like('en', 'videos_common.form.title')),
        ).toHaveValue(' How to sleep well ');

        // Another video is deleted in that tab: the same press works now.
        await user.click(button('videos_common.form.create'));
        expect(post).toHaveBeenCalledTimes(2);

        act(() => options().onFinish({} as never));
        await user.click(button('common.actions.cancel'));
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(
            screen.queryByRole('button', { name: word('console_videos.new') }),
        ).toBeNull();
    });

    it('shows what the server refused, at the field and on top', async () => {
        const user = await open();
        await fill(user);
        await user.click(button('videos_common.form.create'));
        act(() => {
            options().onError({
                topic_id: 'This topic is no longer used.',
                form: 'Some of your videos are not sent yet.',
            });
            options().onFinish({} as never);
        });

        expect(
            screen.getByLabelText(like('en', 'videos_common.form.topic')),
        ).toHaveAccessibleDescription('Error: This topic is no longer used.');
        expect(
            screen.getByText('Some of your videos are not sent yet.'),
        ).toBeInTheDocument();
    });
});
