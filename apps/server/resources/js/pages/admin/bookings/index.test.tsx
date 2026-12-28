// AD-15 (plan-WP-12 decisions 31 and 46, group D): the list, the call list and the search, in four looks,
// and what must never happen: a searched number in an address, a name beside a masked number.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { toast } from '@/kit/feedback/toast';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { OfficeBookingsPage } from '@/types/booking-pages';
import OfficeBookings from './index';
import { called, masked, officeList, toCall } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const on = vi.mocked(router.on);

const CALLS = '/admin/bookings?filter[doctor_out]=1';

type Options = {
    headers?: Record<string, string>;
    onSuccess?: () => void;
    onStart?: () => void;
    onFinish?: () => void;
    onNetworkError?: () => boolean;
    onHttpException?: (response: { status: number }) => unknown;
};
const lastGet = () => {
    const [url, data, options] = get.mock.lastCall ?? [];

    return { url, data, options: options as unknown as Options };
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/bookings');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'AD-15, %s',
    (_name, { locale, theme }) => {
        it('shows the day, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(
                <OfficeBookings {...officeList([masked])} />,
                { locale },
            );

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: w(locale, 'booking_office.title'),
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });

        it('shows whom to call, axe clean', async () => {
            applyTheme(theme);
            setAdminPage(CALLS);
            const { container } = renderKit(
                <OfficeBookings {...officeList([toCall, called])} />,
                { locale },
            );

            expect(
                screen.getByText(w(locale, 'booking_office.calls.body')),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('AD-15, the rows', () => {
    it('keeps a masked number as plain text that names nobody', () => {
        renderKit(<OfficeBookings {...officeList([masked])} />);

        expect(screen.getByText('01••••••321')).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Call 01/ })).toBeNull();
        expect(screen.queryByText(/Ask for/)).toBeNull();
        expect(screen.queryByText(/number of the person/)).toBeNull();
    });

    it('calls with one tap and says whom to ask for', () => {
        setAdminPage(CALLS);
        renderKit(<OfficeBookings {...officeList([toCall])} />);

        expect(
            screen.getByRole('link', { name: 'Call 01712345678' }),
        ).toHaveAttribute('href', 'tel:01712345678');
        expect(
            screen.getByText(
                'Ask for Kamal Hossain. This is the number of the person who looks after the family.',
            ),
        ).toBeInTheDocument();
    });

    it('says who called already and asks for a second call when the doctor can come after all', () => {
        setAdminPage(CALLS);
        renderKit(<OfficeBookings {...officeList([called])} />);

        expect(
            screen.getByText(/^Called: .*, Rafiq Hasan$/),
        ).toBeInTheDocument();
        expect(
            screen.getByText(w('en', 'booking_office.mark.stands_again_body')),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /I have called/ }),
        ).toBeNull();
    });

    it('sends one call for two presses', async () => {
        setAdminPage(CALLS);
        post.mockImplementation((_url, _data, options) => {
            (options as unknown as Options).onStart?.();
        });
        renderKit(<OfficeBookings {...officeList([toCall])} />);
        const press = screen.getByRole('button', {
            name: `I have called about booking ${toCall.number}`,
        });
        await userEvent.click(press);
        await userEvent.click(press);

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe(toCall.calledUrl);
    });

    // WALK-W12A-3, 8: beside the button and for as long as it is so, not in a message that goes away by itself.
    it.each([
        ['the server fails', 'server_failed'],
        ['the line dies', 'line_dead'],
    ])(
        'keeps the list when %s, and says so beside the button',
        async (_how, words) => {
            const error = vi.spyOn(toast, 'error').mockReturnValue('id');
            const says = w('en', `booking_office.${words}`);
            const press = () =>
                userEvent.click(
                    screen.getByRole('button', { name: /I have called/ }),
                );
            setAdminPage(CALLS);
            renderKit(<OfficeBookings {...officeList([toCall])} />);
            await press();
            const options = post.mock.calls[0]?.[2] as unknown as Options;

            act(() => {
                expect(
                    words === 'line_dead'
                        ? options.onNetworkError?.()
                        : options.onHttpException?.({ status: 500 }),
                ).toBe(false);
                options.onFinish?.();
            });
            expect(
                screen.getByText(says).closest('[role="status"]'),
            ).toHaveAttribute('data-tone', 'warning');
            expect(error).not.toHaveBeenCalled();

            await press();
            act(() =>
                (post.mock.lastCall![2] as unknown as Options).onStart?.(),
            );
            expect(screen.queryByText(says)).toBeNull();
        },
    );
});

describe('AD-15, the search', () => {
    const search = async (word: string) => {
        await userEvent.type(screen.getByRole('searchbox'), word);
        await userEvent.click(screen.getByRole('button', { name: 'Search' }));
    };

    it('sends the word in a header and in no address', async () => {
        renderKit(<OfficeBookings {...officeList([masked])} />);
        await search(' ০১৭১২৩৪৫৬৭৮ ');
        const { url, data, options } = lastGet();

        expect(url).toBe('/admin/bookings');
        expect(data).toEqual({});
        expect(options.headers).toEqual({
            'X-Dorodi-Search': encodeURIComponent('০১৭১২৩৪৫৬৭৮'),
        });
    });

    it('asks nothing for an empty word and says so', async () => {
        renderKit(<OfficeBookings {...officeList([masked])} />);
        await userEvent.click(screen.getByRole('button', { name: 'Search' }));

        expect(get).not.toHaveBeenCalled();
        expect(screen.getByRole('searchbox')).toBeInvalid();
    });

    it('says the word again for more rows and for a call, and forgets it on the way back', async () => {
        const { rerender } = renderKit(
            <OfficeBookings {...officeList([masked])} />,
        );
        await search('01712345678');
        act(() => lastGet().options.onSuccess?.());
        rerender(
            <OfficeBookings
                {...officeList([toCall], '/admin/bookings?cursor=c2')}
            />,
        );
        const header = { 'X-Dorodi-Search': '01712345678' };

        expect(
            screen.getByRole('heading', {
                name: w('en', 'booking_office.search.found'),
            }),
        ).toHaveFocus();
        await userEvent.click(
            screen.getByRole('button', { name: /I have called/ }),
        );
        expect(
            (post.mock.lastCall?.[2] as unknown as Options | undefined)
                ?.headers,
        ).toEqual(header);

        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'data.pagination.load_more'),
            }),
        );
        expect(lastGet().url).toBe('/admin/bookings?cursor=c2');
        expect(lastGet().options.headers).toEqual(header);

        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'booking_office.search.clear'),
            }),
        );
        expect(lastGet().options.headers).toBeUndefined();
        act(() => lastGet().options.onSuccess?.());
        expect(
            screen.getByRole('heading', {
                name: w('en', 'booking_office.list.label'),
            }),
        ).toBeInTheDocument();
    });
});

describe('AD-15, more rows', () => {
    const second: OfficeBookingsPage = officeList([
        { ...masked, number: 'BK-2701-000300', url: '/admin/bookings/b-9' },
    ]);

    it('puts the next page under the first', async () => {
        const { rerender } = renderKit(
            <OfficeBookings
                {...officeList([masked], '/admin/bookings?cursor=c2')}
            />,
        );
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'data.pagination.load_more'),
            }),
        );
        rerender(<OfficeBookings {...second} />);

        expect(screen.getAllByRole('article')).toHaveLength(2);
    });

    it('keeps the rows and says so when the line is dead, then a new list replaces them', async () => {
        const { rerender } = renderKit(
            <OfficeBookings
                {...officeList([masked], '/admin/bookings?cursor=c2')}
            />,
        );
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'data.pagination.load_more'),
            }),
        );
        act(() => {
            lastGet().options.onNetworkError?.();
        });

        expect(screen.getAllByRole('article')).toHaveLength(1);
        expect(screen.getByRole('alert')).toBeInTheDocument();

        rerender(<OfficeBookings {...second} />);
        expect(screen.getAllByRole('article')).toHaveLength(1);
        expect(screen.getByText('BK-2701-000300')).toBeInTheDocument();
    });
});

describe('AD-15, the day', () => {
    it('goes to the day after and keeps the state asked for', async () => {
        setAdminPage(
            '/admin/bookings?filter[day]=2027-01-17&filter[status]=confirmed',
        );
        renderKit(<OfficeBookings {...officeList([])} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Day after' }),
        );

        expect(JSON.stringify(lastGet().data)).toContain('2027-01-18');
        expect(JSON.stringify(lastGet().data)).toContain('confirmed');
        expect(screen.getByText('No bookings here')).toBeInTheDocument();
    });

    // WALK-W12A-2, finding D: the second choice stands on the first one, not on what the last answer said.
    it('keeps a choice that is still on its way when the next one is made', async () => {
        setAdminPage('/admin/bookings?filter[day]=2027-01-17');
        renderKit(<OfficeBookings {...officeList([])} />);
        const kind = screen.getByLabelText(
            w('en', 'booking_office.filter.kind'),
        );
        const status = screen.getByLabelText(
            w('en', 'booking_office.filter.status'),
        );
        const after = screen.getByRole('button', { name: 'Day after' });

        await userEvent.selectOptions(kind, 'follow_up');
        const first = lastGet().options;
        await userEvent.selectOptions(status, 'confirmed');
        await userEvent.click(after);
        await userEvent.click(after);
        // The first request ends, because the next one took its place.
        act(() => first.onFinish?.());

        expect(lastGet().data).toEqual({
            filter: {
                day: '2027-01-19',
                kind: 'follow_up',
                status: 'confirmed',
            },
        });
        expect(kind).toHaveValue('follow_up');
        expect(status).toHaveValue('confirmed');

        // It failed: the fields say again what the list shows.
        act(() => lastGet().options.onFinish?.());
        expect(kind).toHaveValue('');
        expect(status).toHaveValue('');
    });

    it.each(['bn', 'en'] as const)(
        'names both views and marks the open one, %s',
        (locale) => {
            setAdminPage(CALLS);
            renderKit(<OfficeBookings {...officeList([])} />, { locale });
            const views = within(
                screen.getByRole('navigation', {
                    name: w(locale, 'booking_office.view.label'),
                }),
            );

            expect(
                views.getByRole('link', {
                    name: like(locale, 'booking_office.view.calls'),
                }),
            ).toHaveAttribute('aria-current', 'page');
            expect(
                screen.getByText(w(locale, 'booking_office.empty.calls.title')),
            ).toBeInTheDocument();
            expect(screen.queryByRole('searchbox')).toBeNull();
        },
    );
});

// The frame says it, once and where the write was sent from (kit/feedback/failed-writes.ts).
it('leaves a dead line to the frame of the page: no second message', () => {
    const error = vi.spyOn(toast, 'error').mockReturnValue('id');
    renderKit(<OfficeBookings {...officeList([toCall])} />);
    const heard = on.mock.calls.filter(
        ([name]) => String(name) === 'networkError',
    );
    const preventDefault = vi.fn();
    heard.forEach(([, listener]) =>
        (listener as unknown as (event: unknown) => void)({
            preventDefault,
            detail: { error: new Error('offline') },
        }),
    );

    expect(preventDefault).toHaveBeenCalledTimes(1);
    expect(error).not.toHaveBeenCalled();
});

describe('AD-15, the kinds', () => {
    it('offers every kind that can be booked, and not a report after a consult', () => {
        renderKit(<OfficeBookings {...officeList([masked])} />);

        const offered = within(
            screen.getByLabelText(w('en', 'booking_office.filter.kind')),
        )
            .getAllByRole<HTMLOptionElement>('option')
            .map((option) => option.value);
        expect(offered).toEqual([
            '',
            'scheduled',
            'instant',
            'follow_up',
            'referral',
            'alert_followup',
        ]);
    });
});

it('makes no empty box when the page was open too long', () => {
    setAdminPage('/admin/bookings', { errors: { expired: '' } });
    renderKit(<OfficeBookings {...officeList([toCall])} />);

    expect(screen.queryByRole('alert')).toBeNull();
});
