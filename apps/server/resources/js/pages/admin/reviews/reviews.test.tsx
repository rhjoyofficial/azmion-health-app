// The reviews for our own people (plan-WP-15 decision 36): no press sends words, a reason is always chosen from the list, and each state offers
// only the steps it has.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ReviewsPage } from '@/types/review-pages';
import Reviews from './list';
import DoctorNotes from './notes';
import {
    pageOf,
    reviewNumbers as numbers,
    reviewRow,
    reviewsPage,
} from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const button = (name: string) => screen.queryByRole('button', { name });

function show(page: Partial<ReviewsPage> = {}, query = '') {
    setAdminPage(`/admin/reviews${query}`);

    return renderKit(<Reviews {...reviewsPage(page)} />);
}

beforeEach(() => {
    vi.clearAllMocks();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'reviews, %s',
    (_name, look) => {
        it('has no axe violation', async () => {
            applyTheme(look.theme);
            setAdminPage('/admin/reviews');
            const { container } = renderKit(
                <Reviews {...reviewsPage({ numbers })} />,
                { locale: look.locale },
            );

            await expectNoAxeViolations(container);
        }, 30_000);
    },
);

it('publishes without sending a word', async () => {
    show();
    await userEvent.click(button('Approve')!);

    expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
        '/admin/reviews/r-1/publish',
        {},
    ]);
});

it.each([
    ['Stars only', 'publish-stars', 'Insults somebody', 'insult', 3],
    ['Refuse', 'refuse', 'Is an advertisement', 'advertising', 3],
] as const)(
    'asks for a reason of its own list: %s',
    async (label, path, reason, value, count) => {
        const user = userEvent.setup();
        show();
        await user.click(button(label)!);
        const window = within(screen.getByRole('alertdialog'));
        expect(window.getAllByRole('radio')).toHaveLength(count);
        await user.click(window.getByRole('button', { name: label }));
        expect(post).not.toHaveBeenCalled();

        await user.click(window.getByRole('radio', { name: reason }));
        await user.click(window.getByRole('button', { name: label }));
        expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
            `/admin/reviews/r-1/${path}`,
            { reason: value },
        ]);
    },
);

it.each([
    ['waiting', '', ['Approve', 'Stars only', 'Refuse']],
    ['published', '?filter[state]=published', ['Stars only', 'Take down']],
    ['stars only', '?filter[state]=stars_only', ['Take down']],
    ['refused', '?filter[state]=refused', ['Approve', 'Stars only']],
    ['taken down', '?filter[state]=taken_down', ['Approve', 'Stars only']],
])('offers the steps of its state, %s', (_state, query, steps) => {
    show({}, query);

    expect(
        ['Approve', 'Stars only', 'Refuse', 'Take down'].filter(
            (name) => button(name) !== null,
        ),
    ).toEqual(steps);
});

it('offers no stars alone where nothing was written, and "read" for a doctor', () => {
    const { unmount } = show({ list: pageOf([reviewRow({ words: null })]) });
    expect(button('Stars only')).toBeNull();
    unmount();

    show({ list: pageOf([reviewRow({ stars: null, marks: [] })]) });
    expect(button('I have read it')).toBeInTheDocument();
    expect(button('Stars only')).toBeNull();
});

it('shows the numbers to whoever gets them', () => {
    const { unmount } = show();
    expect(screen.queryByText('Decisions of the last 90 days')).toBeNull();
    unmount();

    show({ numbers });
    expect(
        screen.getByText('Decisions of the last 90 days'),
    ).toBeInTheDocument();
    expect(
        screen.getByRole('rowheader', { name: 'Nadia Office' }),
    ).toBeInTheDocument();
    expect(screen.getByText('12 days')).toBeInTheDocument();
});

it('shows the notes of the doctors to read, with no step', () => {
    setAdminPage('/admin/consult-notes');
    renderKit(
        <DoctorNotes
            list={pageOf([
                {
                    id: 'n-1',
                    words: 'The line broke three times.',
                    doctor: null,
                    givenAt: '2027-01-15T06:00:00Z',
                },
            ])}
        />,
    );

    expect(screen.getByText('The line broke three times.')).toBeInTheDocument();
    expect(screen.getByText('The doctor has left')).toBeInTheDocument();
});
