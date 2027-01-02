// AD-04 and AD-05 (plan-WP-24 decisions 4, 5 and 9): the numbers of the own work and the desk, in both
// languages, Light and Night, axe clean; a small number is not shown and says why; a line that cannot be
// read says so; an administrator can have a day counted again.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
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
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    StaffDeskLine,
    StaffHomeWork,
    StaffTile,
} from '@/types/auth-pages';
import { HomeWork } from './home-work';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const tile = (key: string, more: Partial<StaffTile> = {}): StaffTile => ({
    key,
    unit: 'count',
    state: 'shown',
    value: 12,
    before: 9,
    url: null,
    ...more,
});

const line = (
    key: string,
    more: Partial<StaffDeskLine> = {},
): StaffDeskLine => ({
    key,
    isUnread: false,
    count: 3,
    hasMore: false,
    since: '2027-01-15T04:00:00Z',
    isDue: false,
    late: 0,
    url: `/admin/${key}`,
    ...more,
});

const work: StaffHomeWork = {
    asOf: '2027-01-15T08:05:00Z',
    span: 'day',
    month: null,
    tiles: [
        tile('consults_done'),
        tile('bookings_coming', { url: '/admin/bookings', before: null }),
        tile('wait_average', { unit: 'seconds', value: 185, before: 60 }),
        tile('money_paid', { unit: 'taka', value: 125000, before: 0 }),
        tile('no_shows', { state: 'unread', value: null, before: null }),
    ],
    desk: [
        line('withdrawals', { isUnread: true, count: null, url: null }),
        line('complaints', { late: 2, isDue: true }),
        line('support_tasks', { count: 1000, hasMore: true }),
        line('unsigned', { url: null }),
    ],
    againUrl: null,
};

afterEach(() => vi.useRealTimers());
beforeEach(() => {
    // The day of the samples: a time alone is a time of today.
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2027-01-15T06:00:00Z'),
    });
    vi.clearAllMocks();
    setAdminPage('/admin', { permissions: [] });
});

/** The row of the desk that holds these words. */
const row = (words: string) =>
    screen.getByText(words).closest('li') as HTMLElement;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the work on the first page, %s',
    (_name, look) => {
        it('has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <HomeWork work={{ ...work, againUrl: '/admin/metrics' }} />,
                { locale: look.locale },
            );

            await expectNoAxeViolations(container);
        });
    },
);

describe('the numbers', () => {
    it('says each number in its own unit, with the day before and the time', () => {
        renderKit(<HomeWork work={work} />);
        const numbers = screen.getByRole('region', { name: 'Today' });

        expect(within(numbers).getByText('As of 2:05 pm')).toBeInTheDocument();
        expect(within(numbers).getAllByText('12')).toHaveLength(2);
        expect(within(numbers).getByText('Yesterday: 9')).toBeInTheDocument();
        expect(within(numbers).getByText('3 min 5 s')).toBeInTheDocument();
        expect(
            within(numbers).getByText('Yesterday: 1 min 0 s'),
        ).toBeInTheDocument();
        expect(within(numbers).getByText('1,25,000৳')).toBeInTheDocument();
        expect(within(numbers).getByText('Yesterday: 0৳')).toBeInTheDocument();
        expect(
            within(numbers).getByText('Cannot be read now'),
        ).toBeInTheDocument();
    });

    it('says money below zero, now and the day before', () => {
        renderKit(
            <HomeWork
                work={{
                    ...work,
                    tiles: [
                        tile('money_ours', {
                            unit: 'taka',
                            value: -1250,
                            before: -40,
                        }),
                    ],
                }}
            />,
        );

        expect(screen.getByText('-1,250৳')).toBeInTheDocument();
        expect(screen.getByText('Yesterday: -40৳')).toBeInTheDocument();
    });

    it('opens the list behind a number that has one', () => {
        renderKit(<HomeWork work={work} />);

        expect(
            screen.getByRole('link', { name: 'Still to come' }),
        ).toHaveAttribute('href', '/admin/bookings');
        expect(
            screen.queryByRole('link', { name: 'Consults done' }),
        ).toBeNull();
    });

    it('explains every number that stands there, and no other', async () => {
        renderKit(<HomeWork work={work} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'What these numbers mean' }),
        );

        expect(
            screen.getByText('Paid consults of this day that have not begun.'),
        ).toBeVisible();
        expect(
            screen.queryByText('Complaints that came on this day.'),
        ).toBeNull();
    });

    it('shows no small number and says why', () => {
        renderKit(
            <HomeWork
                work={{
                    ...work,
                    span: 'month',
                    month: '2026-12',
                    desk: [],
                    tiles: [
                        tile('consults_done', {
                            state: 'small',
                            value: null,
                            before: null,
                        }),
                        tile('complaints_came', { value: 6, before: 5 }),
                    ],
                }}
            />,
        );
        const numbers = screen.getByRole('region', { name: '12/2026' });

        expect(
            within(numbers).getByText('Too few to show'),
        ).toBeInTheDocument();
        expect(
            within(numbers).getByText(
                'A small number could tell who somebody is, so it is not shown.',
            ),
        ).toBeInTheDocument();
        expect(
            within(numbers).getByText('The month before: 5'),
        ).toBeInTheDocument();
        expect(within(numbers).queryByText(/As of/)).toBeNull();
        expect(screen.queryByRole('region', { name: 'Your desk' })).toBeNull();
    });

    it('is not there for whoever has no numbers and no desk', () => {
        const { container } = renderKit(
            <HomeWork work={{ ...work, tiles: [], desk: [] }} />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});

describe('the desk', () => {
    it('says what waits, how much of it is late, and opens its page', () => {
        renderKit(<HomeWork work={work} />);

        expect(
            screen.getByRole('link', { name: 'Complaints' }),
        ).toHaveAttribute('href', '/admin/complaints');
        expect(
            within(row('Complaints')).getByText('2 late'),
        ).toBeInTheDocument();
        expect(
            within(row('Complaints')).getByText(
                'The first due 15/01/2027 10:00 am',
            ),
        ).toBeInTheDocument();
        expect(
            within(row('Phone calls to make')).getByText('More than 1,000'),
        ).toBeInTheDocument();
        expect(
            within(row('Phone calls to make')).getByText(
                'The oldest since 15/01/2027 10:00 am',
            ),
        ).toBeInTheDocument();
    });

    it('says of a line that it cannot be read, and never that nothing waits', () => {
        renderKit(<HomeWork work={work} />);

        expect(
            within(row('Withdrawals of doctors')).getByText(
                'Cannot be read now. The rest of the list is right.',
            ),
        ).toBeInTheDocument();
    });

    it('says who closes a consult that no page here closes', () => {
        renderKit(<HomeWork work={work} />);

        expect(
            within(row('Consults a doctor has not finished')).getByText(
                /supervisor on duty/,
            ),
        ).toBeInTheDocument();
    });

    it('says when nothing waits', () => {
        renderKit(<HomeWork work={{ ...work, desk: [] }} />);

        expect(screen.getByText('Nothing waits for you.')).toBeInTheDocument();
    });
});

describe('count again', () => {
    it('is there for an administrator and sends the day', async () => {
        renderKit(<HomeWork work={{ ...work, againUrl: '/admin/metrics' }} />);
        const user = userEvent.setup();
        await user.click(
            screen.getByRole('button', { name: 'Count a day again' }),
        );
        await user.type(
            await screen.findByRole('textbox', { name: /Day/ }),
            '10/01/2027',
        );
        await user.click(screen.getByRole('button', { name: 'Count again' }));

        expect(post).toHaveBeenCalledWith(
            '/admin/metrics/2027-01-10/again',
            {},
            expect.any(Object),
        );
    });

    // The calendar is heavy, and this is the first page of everybody at work: it comes when somebody asks for it.
    it('brings the choice of the day only when it is opened, and leaves the keyboard where it was', async () => {
        renderKit(<HomeWork work={{ ...work, againUrl: '/admin/metrics' }} />);
        const user = userEvent.setup();
        expect(screen.queryByRole('textbox', { hidden: true })).toBeNull();

        const open = screen.getByRole('button', { name: 'Count a day again' });
        await user.click(open);
        const day = await screen.findByRole('textbox', { name: /Day/ });
        expect(open).toHaveFocus();
        expect(screen.queryByRole('status')).toBeNull();

        await user.tab();
        expect(day).toHaveFocus();
    });

    it('is not there for anybody else', () => {
        renderKit(<HomeWork work={work} />);

        expect(
            screen.queryByRole('button', { name: 'Count a day again' }),
        ).toBeNull();
    });
});
