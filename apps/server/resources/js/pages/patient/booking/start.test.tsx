// PA-24, WB-18: a person with a danger sign reaches 999 and never slides past into a booking. The worst
// cases first: the line is dead, too many tries, our server is down, the list changed under a tick,
// and a sign is ticked while "none of these" is already on its way.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { BookingStartPage } from '@/types/booking-pages';
import BookingStart from './start';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const page: BookingStartPage = {
    barName: null,
    bookingOpen: true,
    coverage: 'covered',
    outsideText: null,
    profileUrl: '/app/account',
    consentUrl: null,
    consentWaits: null,
    dangerList: {
        version: 'list-1',
        signs: [
            { id: 's1', labelBn: 'বুকে ব্যথা', labelEn: 'Chest pain' },
            { id: 's2', labelBn: 'শ্বাস নিতে কষ্ট', labelEn: 'Hard breathing' },
        ],
    },
    clearUntil: null,
    checkUrl: '/app/people/p1/danger-checks',
    nextUrl: '/app/people/p1/book/doctors',
    to: null,
    doctorId: null,
    emergencyUrl: '/app/people/p1/emergency',
    help: {
        number: '999',
        helplines: [
            {
                id: 'h1',
                nameBn: 'স্বাস্থ্য বাতায়ন',
                nameEn: 'Health line',
                number: '16263',
                available: null,
            },
        ],
        hospitals: [
            {
                id: 'o1',
                nameBn: 'বরগুনা হাসপাতাল',
                nameEn: 'Barguna Hospital',
                kind: 'government',
                phone: '+8801712345678',
                address: 'Hospital Road',
                hasEmergency: true,
                lat: null,
                lng: null,
            },
        ],
    },
};
const t = (key: string, values = {}) => w('en', `booking_find.${key}`, values);
const show = (over: Partial<BookingStartPage> = {}) =>
    renderKit(<BookingStart {...page} {...over} />);
const none = () => screen.queryByRole('button', { name: t('start.none') });
const some = () => screen.getByRole('button', { name: t('start.some') });
const chest = () => screen.getByRole('checkbox', { name: 'Chest pain' });
const callLinks = () =>
    screen
        .getAllByRole('link')
        .filter((link) => link.getAttribute('href') === 'tel:999');
const sent = (nth = 0) => {
    const [url, data, options] = post.mock.calls[nth];

    return { url, data, options: options as VisitOptions };
};

useLooks();

afterEach(() => vi.useRealTimers());
beforeEach(() => {
    // The day of the samples: a time alone is a time of today.
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2027-01-15T06:00:00Z'),
    });
    post.mockReset();
    signedIn({}, '/app/people/p1/book');
});

describe('the danger questions', () => {
    it('sends no sign and the version of the list, once for a double press', async () => {
        show({ doctorId: 'd1' });
        const button = none()!;

        await userEvent.dblClick(button);

        expect(post).toHaveBeenCalledTimes(1);
        expect(sent()).toMatchObject({
            url: page.checkUrl,
            data: { version: 'list-1', signs: [], doctor: 'd1' },
        });
    });

    it('shows 999 at once after a tick, sends nothing yet and takes the way on away', async () => {
        show();
        await userEvent.click(chest());

        expect(post).not.toHaveBeenCalled();
        expect(none()).toBeNull();
        expect(
            screen.queryByRole('link', { name: t('start.go_on') }),
        ).toBeNull();
        const alert = screen.getByRole('alert');
        expect(alert).toHaveTextContent(t('start.ticked_title'));
        expect(
            within(alert).getByRole('link', { name: /999/ }),
        ).toHaveAttribute('href', 'tel:999');
    });

    it('sends what is ticked', async () => {
        show();
        await userEvent.click(chest());
        await userEvent.click(some());

        expect(sent().data).toEqual({ version: 'list-1', signs: ['s1'] });
    });

    it('sends where the person goes on, when it is a doctor now', async () => {
        show({ to: 'instant' });
        await userEvent.click(chest());
        await userEvent.click(some());

        expect(sent().data).toEqual({
            version: 'list-1',
            signs: ['s1'],
            to: 'instant',
        });
    });

    it('gives the way on back when a tick was a mistake', async () => {
        show();
        await userEvent.click(chest());
        await userEvent.click(chest());

        expect(none()).not.toBeNull();
        expect(screen.getByRole('alert')).toBeEmptyDOMElement();
    });

    it('stops "none of these" on its way when a sign is ticked meanwhile', async () => {
        show();
        await userEvent.click(none()!);
        const cancel = vi.fn();
        act(() => sent().options.onCancelToken?.({ cancel }));

        await userEvent.click(chest());

        expect(cancel).toHaveBeenCalledTimes(1);
        expect(none()).toBeNull();
        expect(some()).toBeEnabled();
    });
});

describe('when the answer does not reach us', () => {
    it.each([
        ['too many tries', 429, 'start.failed_limit'],
        ['a broken server', 500, 'start.failed_server'],
    ])('keeps 999 and the helplines after %s', async (_name, status, words) => {
        show();
        await userEvent.click(none()!);
        let shown: unknown;
        act(() => {
            shown = sent().options.onHttpException?.({
                status,
                data: '',
                headers: {},
            } as never);
            sent().options.onFinish?.({} as never);
        });

        // Nothing may open over the page: Inertia's own dialog would hide 999.
        expect(shown).toBe(false);
        const alert = screen.getByRole('alert');
        expect(alert).toHaveTextContent(t(words));
        expect(within(alert).getByRole('link', { name: /999/ })).toBeVisible();
        expect(screen.getByRole('link', { name: /16263/ })).toHaveAttribute(
            'href',
            'tel:16263',
        );
        expect(none()).toBeEnabled();
    });

    it('says with a tick and a dead line: do not wait, and shows the hospitals that came with the page', async () => {
        show();
        await userEvent.click(chest());
        await userEvent.click(some());
        let shown: unknown;
        act(() => {
            shown = sent().options.onNetworkError?.(new Error('down'));
            sent().options.onFinish?.({} as never);
        });

        expect(shown).toBe(false);
        expect(screen.getByRole('alert')).toHaveTextContent(
            t('start.failed_ticked'),
        );
        expect(
            screen.getByRole('heading', { name: 'Barguna Hospital' }),
        ).toBeVisible();
        expect(none()).toBeNull();
        expect(some()).toBeEnabled();
    });

    it('does not offer the way on after the list changed under a tick, until the person says so', async () => {
        show();
        await userEvent.click(chest());
        await userEvent.click(some());
        act(() => {
            sent().options.onError?.({ dangerCheck: 'The questions changed.' });
            sent().options.onFinish?.({} as never);
        });

        expect(screen.getByRole('alert')).toHaveTextContent(
            t('start.stopped_title'),
        );
        expect(
            within(screen.getByRole('alert')).getByRole('link', {
                name: /999/,
            }),
        ).toBeVisible();
        expect(none()).toBeNull();
        expect(chest()).not.toBeChecked();

        await userEvent.click(
            screen.getByRole('button', { name: t('start.stopped_again') }),
        );
        expect(none()).not.toBeNull();
    });

    it('asks the new questions again after the list changed under "none of these"', async () => {
        const { rerender } = show();
        await userEvent.click(none()!);
        act(() => {
            sent().options.onError?.({ dangerCheck: 'The questions changed.' });
            sent().options.onFinish?.({} as never);
        });
        signedIn({ errors: { dangerCheck: 'The questions changed.' } });
        rerender(<BookingStart {...page} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'The questions changed.',
        );
        expect(none()).toBeEnabled();
    });
});

describe('what stands in the way of a booking', () => {
    it('goes on without questions when the list cannot be read, with 999 beside it', () => {
        show({ dangerList: null });

        expect(
            screen.getByRole('link', { name: t('start.go_on') }),
        ).toHaveAttribute('href', page.nextUrl);
        expect(callLinks().length).toBeGreaterThan(1);
        expect(screen.queryAllByRole('checkbox')).toEqual([]);
    });

    it('gives no way on while the server says wait, with 999 and no word of a sign', () => {
        show({ dangerList: null, nextUrl: null });

        expect(screen.getByText(t('start.no_list_wait_body'))).toBeVisible();
        expect(screen.queryByText(t('start.no_list_body'))).toBeNull();
        expect(
            screen.queryByRole('link', { name: t('start.go_on') }),
        ).toBeNull();
        expect(callLinks().length).toBeGreaterThan(1);
    });

    it('asks nothing twice while an answer counts, and asks again when something changed', async () => {
        show({ clearUntil: '2027-01-15T08:30:00Z' });

        expect(
            screen.getByText(t('start.clear_body', { time: '2:30 pm' })),
        ).toBeVisible();
        expect(
            screen.getByRole('link', { name: t('start.go_on') }),
        ).toHaveAttribute('href', page.nextUrl);
        await userEvent.click(
            screen.getByRole('button', { name: t('start.again') }),
        );
        expect(chest()).toBeVisible();
        expect(
            screen.queryByRole('link', { name: t('start.go_on') }),
        ).toBeNull();
    });

    it('says that the area is not served, in the words of the office, before anything is picked', () => {
        show({ coverage: 'not_covered', outsideText: 'Only Barguna for now.' });

        expect(screen.getByText('Only Barguna for now.')).toBeVisible();
        expect(
            screen.getByRole('link', { name: t('start.to_profile') }),
        ).toHaveAttribute('href', '/app/account');
        expect(chest()).toBeVisible();
    });

    it('gives no way to a profile the viewer may not change', () => {
        show({ coverage: 'area_unknown', profileUrl: null });

        expect(screen.getByText(t('start.no_area_title'))).toBeVisible();
        expect(
            screen.queryByRole('link', { name: t('start.to_profile') }),
        ).toBeNull();
    });

    it('leads to the terms and says when booking is not open yet', () => {
        show({ consentUrl: '/app/consents/renew', bookingOpen: false });

        expect(
            screen.getByRole('link', { name: t('start.to_terms') }),
        ).toHaveAttribute('href', '/app/consents/renew');
        expect(screen.getByText(t('start.not_open_title'))).toBeVisible();
    });

    it('tells a caregiver who may not agree to the terms who can, and gives no button that would refuse them', () => {
        show({
            consentWaits: 'Only the person or the family manager can agree.',
        });

        expect(
            screen.getByText(
                'Only the person or the family manager can agree.',
            ),
        ).toBeVisible();
        expect(
            screen.queryByRole('link', { name: t('start.to_terms') }),
        ).toBeNull();
    });

    it('says for whom this is, from the page and never from the picked person', () => {
        signedIn({
            pickedPerson: {
                personId: 'p9',
                name: 'Somebody Else',
                backUrl: '/x',
            },
        });
        show({ barName: 'Nusrat Jahan' });

        expect(screen.getByText(/Nusrat Jahan/)).toBeVisible();
        expect(screen.queryByText(/Somebody Else/)).toBeNull();
    });

    it('shows no bar for the own person, whoever is picked', () => {
        signedIn({
            pickedPerson: {
                personId: 'p9',
                name: 'Somebody Else',
                backUrl: '/x',
            },
        });
        show();

        expect(screen.queryByText(/Somebody Else/)).toBeNull();
    });
});

it.each(looks)('has no accessibility fault in %s %s', async (locale, theme) => {
    wear(theme);
    const { container } = renderKit(<BookingStart {...page} />, { locale });

    await userEvent.click(screen.getAllByRole('checkbox')[0]);
    await expectNoAxeViolations(container);
});

describe('the window that says the session ends', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it.each([
        ['before the end', 29],
        ['after the end', 31],
    ])(
        '%s: 999 and the helplines stand in it, also with a sign ticked',
        (_when, minutes) => {
            vi.useFakeTimers({ shouldAdvanceTime: false });
            signedIn(
                {
                    sessionTimeout: {
                        idleMinutes: 30,
                        warnBeforeSeconds: 120,
                        keepaliveUrl: '/session/keepalive',
                        signOutUrl: '/sign-out',
                    },
                },
                '/app/people/p1/book',
            );
            show({
                help: {
                    ...page.help,
                    helplines: [
                        {
                            id: 'h0',
                            nameBn: 'জাতীয় জরুরি সেবা',
                            nameEn: 'National emergency service',
                            number: '999',
                            available: null,
                        },
                        ...page.help.helplines,
                    ],
                },
            });
            fireEvent.click(chest());
            act(() => {
                vi.advanceTimersByTime(minutes * 60_000);
            });
            const numbers = [
                ...screen
                    .getByRole('dialog')
                    .querySelectorAll<HTMLAnchorElement>('a[href^="tel:"]'),
            ].map((one) => one.getAttribute('href'));

            // 999 once, on its button: a second one in the list pushes the other lines off a small phone.
            expect(numbers).toEqual(['tel:999', 'tel:16263']);
        },
    );
});
