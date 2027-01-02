// PA-21: the directory for the person in the address. What is searched and the field of medicine say
// something about that person: they travel in headers and never in an address, also with "more".
import { router } from '@inertiajs/react';
import { router as history } from '@inertiajs/core';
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
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { BookableDoctor, BookingDoctorsPage } from '@/types/booking-pages';
import BookingDoctors from './doctors';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

const HERE = '/app/people/p1/book/doctors';
const doctor = (id: string, name: string): BookableDoctor => ({
    doctor: {
        id,
        name,
        title: 'Dr.',
        photoUrl: null,
        photoSmallUrl: null,
        specialities: ['Medicine'],
        qualificationLine: 'MBBS',
        bmdcNumber: 'A-1',
        languages: ['bn'],
        feeFromTaka: 500,
        nextFreeAt: '2027-01-15T10:30:00Z',
        isSample: true,
    },
    timesUrl: `${HERE}/${id}`,
});
const list = (rows: BookableDoctor[], next: string | null = null) => ({
    data: rows,
    meta: { limit: 20, has_more: next !== null, next_cursor: next && 'abc' },
    links: { next },
});
const page: BookingDoctorsPage = {
    barName: null,
    doctors: list(
        [doctor('d1', 'Sadia Islam'), doctor('d2', 'Tanvir Ahmed')],
        `${HERE}?cursor=sealed`,
    ),
    specialities: [
        { slug: 'medicine', name: 'Medicine' },
        { slug: 'gynaecology', name: 'Gynaecology' },
    ],
    bookingOpen: true,
    checkUrl: null,
    referral: null,
    emergencyUrl: '/app/people/p1/emergency',
};
const t = (key: string, values = {}) => w('en', `booking_find.${key}`, values);
const show = (over: Partial<BookingDoctorsPage> = {}) =>
    renderKit(<BookingDoctors {...page} {...over} />);
const names = () =>
    screen.getAllByRole('heading', { level: 2 }).map((one) => one.textContent);
const last = () => {
    const [url, data, options] = get.mock.calls.at(-1)!;

    return { url: url as string, data, options: options as VisitOptions };
};
const arrive = (doctors: BookingDoctorsPage['doctors']) =>
    act(() => {
        const { options } = last();
        options.onSuccess?.({ props: { doctors } } as never);
        options.onFinish?.({} as never);
    });
const search = async (word: string) => {
    await userEvent.type(screen.getByRole('searchbox'), word);
    await userEvent.click(
        screen.getByRole('button', { name: t('doctors.search_button') }),
    );
};

useLooks();

beforeEach(() => {
    get.mockReset();
    // A new entry of the history: nothing of the test before is remembered in it.
    history.remember(undefined, 'booking-doctors');
    signedIn({}, HERE);
    window.history.replaceState({}, '', HERE);
});

describe('the search and the field of medicine', () => {
    it('sends the word in a header and leaves the address alone', async () => {
        show();
        await search('জরিনা');

        expect(last().url).toBe(HERE);
        expect(last().data).toEqual({});
        expect(last().options).toMatchObject({
            headers: { 'X-Dorodi-Search': encodeURIComponent('জরিনা') },
            preserveUrl: true,
            only: ['doctors'],
        });
    });

    it('sends the field in the other header, together with the word', async () => {
        show();
        await search('sadia');
        arrive(list([doctor('d1', 'Sadia Islam')], `${HERE}?cursor=second`));
        await userEvent.click(
            screen.getByRole('button', { name: 'Gynaecology' }),
        );

        const headers = {
            'X-Dorodi-Search': 'sadia',
            'X-Dorodi-Filter': encodeURIComponent('speciality=gynaecology'),
        };
        expect(last().url).toBe(HERE);
        expect(last().options.headers).toEqual(headers);
        arrive(list([doctor('d1', 'Sadia Islam')], `${HERE}?cursor=third`));

        // The cursor holds neither of them, so the next page needs both again.
        await userEvent.click(
            screen.getByRole('button', { name: t('doctors.more') }),
        );
        expect(last().url).toBe(`${HERE}?cursor=third`);
        expect(last().options).toMatchObject({ headers, preserveUrl: true });
    });

    it('adds the next page below and shows nobody twice', async () => {
        show();
        await userEvent.click(
            screen.getByRole('button', { name: t('doctors.more') }),
        );
        arrive(list([doctor('d2', 'Tanvir Ahmed'), doctor('d3', 'Rina Das')]));

        expect(names()).toHaveLength(3);
        expect(
            screen.queryByRole('button', { name: t('doctors.more') }),
        ).toBeNull();
    });

    it('keeps a word that is still on its way when a field is chosen, and shows the choice at once', async () => {
        show();
        await search('sadia');
        const chip = screen.getByRole('button', { name: 'Gynaecology' });
        await userEvent.click(chip);

        expect(last().options.headers).toMatchObject({
            'X-Dorodi-Search': 'sadia',
            'X-Dorodi-Filter': 'speciality%3Dgynaecology',
        });
        expect(chip).toHaveAttribute('aria-pressed', 'true');
    });

    it('leads back to all doctors when nobody was found', async () => {
        show();
        await search('zzz');
        arrive(list([]));

        expect(screen.getByText(t('doctors.none_title'))).toBeVisible();
        await userEvent.click(
            screen.getByRole('button', { name: t('doctors.clear') }),
        );
        expect(last().options.headers ?? {}).toEqual({});
        arrive(list([doctor('d1', 'Sadia Islam')]));
        expect(screen.getByRole('searchbox')).toHaveValue('');
        expect(names()).toHaveLength(1);
    });

    it('shows the same list and says what it was asked with after a look at one doctor and back', async () => {
        const { unmount } = show();
        await search('sadia');
        arrive(list([doctor('d1', 'Sadia Islam')]));
        unmount();

        // Back gives the page the props of its first visit; the list on it was a later one.
        show();
        expect(names()).toEqual(['Dr. Sadia Islam']);
        expect(screen.getByRole('searchbox')).toHaveValue('sadia');
    });

    it('keeps the doctors and says so when the line is dead', async () => {
        show();
        await search('sadia');
        act(() => {
            expect(last().options.onNetworkError?.(new Error('x'))).toBe(false);
            last().options.onFinish?.({} as never);
        });

        expect(screen.getByText(t('doctors.failed'))).toBeVisible();
        expect(names()).toHaveLength(2);
    });
});

describe('around the list', () => {
    it('opens the times of one doctor and names whose they are', () => {
        show();

        expect(
            screen.getByRole('link', {
                name: t('doctors.times_of', { name: 'Sadia Islam' }),
            }),
        ).toHaveAttribute('href', `${HERE}/d1`);
    });

    it('keeps 999 and the emergency page one tap away', () => {
        show();
        const line = screen.getByRole('region', {
            name: t('danger_line.title'),
        });

        expect(within(line).getByRole('link', { name: /999/ })).toHaveAttribute(
            'href',
            'tel:999',
        );
        expect(
            within(line).getByRole('link', { name: t('danger_line.help') }),
        ).toHaveAttribute('href', page.emergencyUrl);
    });

    it('leads back to the questions when no answer counts any more', () => {
        show({ checkUrl: '/app/people/p1/book' });

        expect(
            screen.getByRole('link', { name: t('doctors.check_due_button') }),
        ).toHaveAttribute('href', '/app/people/p1/book');
    });

    it('says that nothing can be booked yet', () => {
        show({ bookingOpen: false });

        expect(screen.getByText(t('start.not_open_title'))).toBeVisible();
    });
});

it.each(looks)('has no accessibility fault in %s %s', async (locale, theme) => {
    wear(theme);
    const { container } = renderKit(<BookingDoctors {...page} />, { locale });

    await expectNoAxeViolations(container);
});

describe('the window that says the session ends', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it.each([
        ['before the end', 29],
        ['after the end', 31],
    ])('%s: 999 stands in it', (_when, minutes) => {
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
            HERE,
        );
        show();
        act(() => {
            vi.advanceTimersByTime(minutes * 60_000);
        });
        const numbers = [
            ...screen
                .getByRole('dialog')
                .querySelectorAll<HTMLAnchorElement>('a[href^="tel:"]'),
        ].map((one) => one.getAttribute('href'));

        expect(numbers).toEqual(['tel:999']);
    });
});

describe('with a referral to any doctor of a field', () => {
    const sent = {
        kind: 'referral',
        from: 'Dr. Haque',
        speciality: 'gynaecology',
    } as const;

    it('has the field chosen and says who sent the patient', () => {
        show({ referral: sent });

        expect(
            screen.getByRole('button', { name: 'Gynaecology' }),
        ).toHaveAttribute('aria-pressed', 'true');
        expect(
            screen.getByText(
                'Dr. Haque asked you to see a doctor of this field: Gynaecology. The price is that of a normal consult.',
            ),
        ).toBeVisible();
    });

    it('asks for more of the same field, and for all when the patient wants all', async () => {
        show({ referral: sent });
        await userEvent.click(
            screen.getByRole('button', { name: t('doctors.more') }),
        );
        expect(last().options.headers).toEqual({
            'X-Dorodi-Filter': 'speciality%3Dgynaecology',
        });

        await userEvent.click(
            screen.getByRole('button', { name: t('doctors.all') }),
        );
        expect(last().options.headers).toEqual({});
        expect(last().url).not.toContain('referral');
    });
});
