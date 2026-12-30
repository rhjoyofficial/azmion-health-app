// The office and the calls (plan-WP-16, routes): the day, one consult, and what waits for an answer, in four looks.
import { router } from '@inertiajs/react';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import OfficeConsults from './index';
import { consultPage, consultRow, consultsPage, waitingRow } from './samples';
import OfficeConsult from './show';
import OfficeWaiting from './waiting';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);

const unjudged = {
    ...waitingRow,
    id: 'c2',
    why: 'unjudged' as const,
    number: 'BK-2701-000200',
    isLate: false,
    statement: null,
    answerUrl: null,
};
const pages = {
    'the day': <OfficeConsults {...consultsPage([consultRow])} />,
    'one consult': <OfficeConsult {...consultPage} />,
    'what waits': (
        <OfficeWaiting
            waiting={[waitingRow, unjudged]}
            hasMore={false}
            asked="c1"
        />
    ),
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/consults');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the calls for the office, %s',
    (_name, { locale, theme }) => {
        it.each(Object.entries(pages))('%s, axe clean', async (_page, page) => {
            applyTheme(theme);
            const { container } = renderKit(page, { locale });
            await expectNoAxeViolations(container);
        });
    },
);

it('says of each consult how it stands and leads to it', () => {
    renderKit(pages['the day'], { locale: 'en' });

    expect(screen.getAllByText('Waits for the office')[0]).toBeVisible();
    expect(screen.getAllByText('12 min 30 s')[0]).toBeVisible();
    expect(
        document.querySelector('a[href="/admin/consults/c1/call"]'),
    ).not.toBeNull();
});

it('says who could not come in and why, and what nobody saw', () => {
    renderKit(pages['one consult'], { locale: 'en' });

    expect(
        screen.getByText('no microphone', { exact: false }),
    ).toBeInTheDocument();
    expect(
        screen.getByText('Times nobody looked', { exact: false }),
    ).toBeVisible();
});

it('says of a doctor that the patient went on to another one', () => {
    renderKit(pages['one consult'], { locale: 'en' });

    expect(
        screen.getAllByText('The patient went on to another doctor'),
    ).toHaveLength(1);
});

it('answers with a reason and a key, and sends the same key again after a lost answer', async () => {
    const user = userEvent.setup();
    renderKit(pages['what waits'], { locale: 'en' });
    await user.click(
        screen.getByRole('button', { name: 'Not enough, money back' }),
    );
    const dialog = await screen.findByRole('alertdialog');
    await user.type(within(dialog).getByRole('textbox'), 'There was no sound.');
    requestJson.mockResolvedValueOnce({
        ok: false,
        status: 0,
        errors: {},
        code: null,
        message: null,
    });
    const send = within(dialog).getByRole('button', {
        name: 'Not enough, money back',
    });
    await user.click(send);
    expect(await within(dialog).findByRole('alert')).toBeVisible();
    requestJson.mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: { isAnswered: true },
    });
    await user.click(send);
    await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
    const [first, second] = requestJson.mock.calls;

    expect(first?.[0]).toBe('/admin/consults/c1/enough');
    expect(first?.[1].body).toEqual({
        is_enough: false,
        reason: 'There was no sound.',
    });
    expect(second?.[1].headers).toEqual(first?.[1].headers);
});

it('has no answer for a consult of which nobody knows who was there', () => {
    renderKit(
        <OfficeWaiting waiting={[unjudged]} hasMore={false} asked={null} />,
        { locale: 'en' },
    );

    expect(screen.queryByRole('button', { name: /enough/i })).toBeNull();
    expect(
        screen.getByRole('link', { name: 'Open the booking' }),
    ).toHaveAttribute('href', '/admin/bookings/b1');
});

it('says when the consult of a notice does not wait any more', () => {
    renderKit(<OfficeWaiting waiting={[]} hasMore={false} asked="c9" />, {
        locale: 'en',
    });

    expect(
        screen.getByText('This consult does not wait any more.'),
    ).toBeVisible();
});
