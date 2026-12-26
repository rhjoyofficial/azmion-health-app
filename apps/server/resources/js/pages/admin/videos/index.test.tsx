// The library of the staff (plan-WP-23, 23a; Figma AD-67): every video, whose it is, what waits, what hangs; and of a video a
// doctor has not sent no more than that it is there.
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
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { PRESSURE, libraryRow, videoLibrary } from '@/kit/test/video-fixtures';
import VideoLibrary from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const word = (key: string, values = {}) => w('en', key, values);
const rows = () => screen.getAllByRole('row').slice(1);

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
    setAdminPage('/admin/videos');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the library, %s',
    (_name, look) => {
        it('has words for every row, axe clean', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <VideoLibrary {...videoLibrary()} />,
                { locale: look.locale },
            );

            expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
                w(look.locale, 'admin_videos.title'),
            );
            expect(container.textContent).not.toMatch(/_videos\.|_common\./);
            await expectNoAxeViolations(container);
        });
    },
);

it('of a video that was not sent: whose it is and where it stands, and that the doctor has not sent it in the place of the title', () => {
    renderKit(<VideoLibrary {...videoLibrary()} />);
    const row = rows()[1]!;
    const link = within(row).getByRole('link');

    expect(link).toHaveAccessibleName(
        'Not sent by the doctor yet, Dr. Sample Rahman',
    );
    expect(row).toHaveTextContent('Dr. Sample Rahman');
    expect(row).not.toHaveTextContent(word('videos_common.state.ready'));
    expect(row).toHaveTextContent('3:04');
    expect(row).not.toHaveTextContent('Blood pressure');
    expect(row).not.toHaveTextContent('null');
});

describe('a state in the words of the staff', () => {
    const company = { kind: 'company' } as const;
    const { publisher: doctor } = libraryRow();

    it.each([
        ['draft', doctor, 'Not sent by the doctor yet'],
        ['ready', doctor, 'Not sent by the doctor yet'],
        ['draft', company, 'No film yet'],
        ['processing', company, 'Being prepared'],
        ['failed', doctor, 'The film could not be prepared'],
        ['in_review', doctor, 'Waiting for approval'],
        ['rejected', doctor, 'Sent back to the doctor'],
        ['published', company, 'Published'],
        ['unpublished', doctor, 'Taken off'],
    ] as const)('%s', (state, publisher, words) => {
        renderKit(
            <VideoLibrary
                {...videoLibrary({
                    videos: {
                        ...videoLibrary().videos,
                        data: [libraryRow({ state, publisher })],
                    },
                })}
            />,
        );

        expect(within(rows()[0]!).getByText(words)).toBeInTheDocument();
    });

    it('the filter has the same words, and no two choices that read alike', () => {
        renderKit(<VideoLibrary {...videoLibrary()} />);
        const labels = within(
            screen.getByRole('combobox', {
                name: word('admin_videos.column.state'),
            }),
        )
            .getAllByRole('option')
            .map((option) => option.textContent);

        expect(labels.slice(1)).toEqual([
            'No film yet, or not sent by the doctor yet',
            'Being prepared',
            'The film could not be prepared',
            'Not sent by the doctor yet, the film is ready',
            'Waiting for approval',
            'Sent back to the doctor',
            'Published',
            'Taken off',
        ]);
    });
});

describe('the views of a video that was never published', () => {
    it('in the table: a mark, and "not published yet" for whoever listens', () => {
        renderKit(<VideoLibrary {...videoLibrary()} />);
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
        renderKit(<VideoLibrary {...videoLibrary()} />);
        const cards = within(screen.getByRole('main'))
            .getAllByRole('listitem')
            .filter((card) => card.querySelector('dl') !== null);
        const views = word('admin_videos.column.views');

        expect(within(cards[0]!).queryByText(views)).toBeNull();
        expect(within(cards.at(-1)!).getByText(views)).toBeInTheDocument();
        expect(within(cards.at(-1)!).getByText('412')).toBeInTheDocument();
    });
});

it('says what hangs, and which doctor cannot be booked', () => {
    renderKit(
        <VideoLibrary
            {...videoLibrary({
                videos: {
                    ...videoLibrary().videos,
                    data: [
                        videoLibrary().videos.data[0]!,
                        libraryRow({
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
    );

    expect(rows()[0]).toHaveTextContent(
        word('admin_videos.stuck', { minutes: 95 }),
    );
    expect(rows()[1]).toHaveTextContent(word('admin_videos.not_listed_short'));
    expect(rows()[1]).toHaveTextContent('BMDC SAMPLE-0001');
});

it('marks the film that failed on our side: it waits for staff', () => {
    const failed = { state: 'failed' as const, title: null };
    renderKit(
        <VideoLibrary
            {...videoLibrary({
                videos: {
                    ...videoLibrary().videos,
                    data: [
                        libraryRow({ ...failed, waitsForStaff: true }),
                        libraryRow({ ...failed, href: '/admin/videos/2' }),
                    ],
                },
            })}
        />,
    );

    expect(rows()[0]).toHaveTextContent(word('admin_videos.our_side'));
    expect(rows()[1]).not.toHaveTextContent(word('admin_videos.our_side'));
});

it('leads to what waits, to the topics and has three filters', () => {
    renderKit(<VideoLibrary {...videoLibrary()} />);

    expect(
        screen.getByText(/3 videos wait\..*The oldest one since 13\/01\/2027/),
    ).toBeInTheDocument();
    expect(
        screen.getByRole('link', { name: word('admin_videos.waiting_open') }),
    ).toHaveAttribute('href', '/admin/videos/review');
    expect(
        screen.getByRole('link', { name: word('admin_videos.topics') }),
    ).toHaveAttribute('href', '/admin/videos/topics');
    expect(screen.getAllByRole('combobox')).toHaveLength(3);
    expect(screen.queryByRole('searchbox')).toBeNull();
});

it('finds videos also by a topic that is switched off, and says that it is', () => {
    renderKit(<VideoLibrary {...videoLibrary()} />);
    const off = word('admin_videos.filter.topic_off', {
        name: PRESSURE.name.en,
    });

    expect(screen.getByRole('option', { name: 'Diabetes' })).toHaveValue(
        videoLibrary().topics[0]!.id,
    );
    expect(screen.getByRole('option', { name: off })).toHaveValue(PRESSURE.id);
});

it('shows whoever only reads no way to approve, to make or to change topics', () => {
    renderKit(
        <VideoLibrary
            {...videoLibrary({
                create: null,
                unfinished: null,
                review: null,
                topicsHref: null,
            })}
        />,
    );
    const main = within(screen.getByRole('main'));

    expect(
        main.queryByRole('button', { name: word('admin_videos.new') }),
    ).toBeNull();
    expect(
        main.queryByRole('link', { name: word('admin_videos.waiting_open') }),
    ).toBeNull();
    expect(
        main.queryByRole('link', { name: word('admin_videos.topics') }),
    ).toBeNull();
});

it('says why no company video more can be begun, in the place of a form that would be refused', () => {
    const { rerender } = renderKit(
        <VideoLibrary
            {...videoLibrary({ create: null, unfinished: { now: 3, max: 3 } })}
        />,
    );
    const why = word('admin_videos.unfinished_full', { max: 3 });

    expect(screen.getByText(why)).toBeInTheDocument();
    expect(
        screen.queryByRole('button', { name: word('admin_videos.new') }),
    ).toBeNull();

    rerender(<VideoLibrary {...videoLibrary()} />);
    expect(screen.queryByText(why)).toBeNull();
});

it('makes a company video, with a key', async () => {
    renderKit(<VideoLibrary {...videoLibrary()} />);
    await userEvent.click(
        screen.getByRole('button', { name: word('admin_videos.new') }),
    );
    const sheet = within(screen.getByRole('dialog'));
    await userEvent.type(
        sheet.getByLabelText(like('en', 'videos_common.form.title')),
        'Washing hands',
    );
    await userEvent.selectOptions(
        sheet.getByLabelText(like('en', 'videos_common.form.topic')),
        PRESSURE.id,
    );
    await userEvent.click(
        sheet.getByLabelText(word('videos_common.form.speech')),
    );
    await userEvent.click(
        sheet.getByRole('button', { name: word('videos_common.form.create') }),
    );

    expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
        '/admin/videos',
        {
            title: 'Washing hands',
            description: null,
            topic_id: PRESSURE.id,
            language: 'bn',
            has_speech: false,
        },
    ]);
    expect(
        (post.mock.calls[0]![2] as { headers: Record<string, string> }).headers[
            'Idempotency-Key'
        ],
    ).toBeDefined();
    act(() => {
        const heard = post.mock.calls[0]![2] as Required<VisitOptions>;
        heard.onHttpException({
            status: 303,
            headers: { 'idempotent-replayed': 'true' },
            data: '',
        } as never);
        heard.onFinish({} as never);
    });
    expect(visit.mock.calls.at(-1)![0]).toBe('/admin/videos');
});

it('keeps the form and what was typed when the limit was reached in another tab meanwhile', async () => {
    const { rerender } = renderKit(<VideoLibrary {...videoLibrary()} />);
    await userEvent.click(
        screen.getByRole('button', { name: word('admin_videos.new') }),
    );
    const title = () =>
        within(screen.getByRole('dialog')).getByLabelText(
            like('en', 'videos_common.form.title'),
        );
    await userEvent.type(title(), 'Washing hands');
    rerender(
        <VideoLibrary
            {...videoLibrary({ create: null, unfinished: { now: 3, max: 3 } })}
        />,
    );

    expect(title()).toHaveValue('Washing hands');
});
