// PA-25: 999 first, the helplines, the hospitals of one place. Nothing that fails takes the numbers away
// and nobody is kept on the page.
import { http, router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen } from '@testing-library/react';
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
import type { BookingEmergencyPage } from '@/types/booking-pages';
// It starts lib/forget-history.ts, as in the app.
import '@/kit/theme/kit-root';
import BookingEmergency from './emergency';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

const page: BookingEmergencyPage = {
    barName: null,
    help: {
        number: '999',
        helplines: [
            {
                id: 'h1',
                nameBn: 'স্বাস্থ্য বাতায়ন',
                nameEn: 'Health line',
                number: '16263',
                available: 'Day and night',
            },
        ],
        hospitals: [
            {
                id: 'o1',
                nameBn: 'বরগুনা হাসপাতাল',
                nameEn: 'Barguna Hospital',
                kind: 'government',
                phone: '01712-345678',
                address: 'Hospital Road',
                hasEmergency: true,
                lat: '22.15',
                lng: '90.11',
            },
            {
                id: 'o2',
                nameBn: 'আমতলী ক্লিনিক',
                nameEn: 'Amtali Clinic',
                kind: 'clinic',
                phone: null,
                address: null,
                hasEmergency: false,
                lat: null,
                lng: null,
            },
        ],
    },
    place: { id: 'u1', nameBn: 'বরগুনা সদর', nameEn: 'Barguna Sadar' },
    areasUrl: '/api/v1/emergency-help/areas',
    doctorNowUrl: null,
    leftUrl: '/app/people/p1/danger-checks/c1/left',
    homeUrl: '/app',
};
const t = (key: string, values = {}) => w('en', `booking_find.${key}`, values);
const show = (over: Partial<BookingEmergencyPage> = {}) =>
    renderKit(<BookingEmergency {...page} {...over} />);
const areas = {
    data: [
        {
            id: 'd1',
            name_bn: 'বরগুনা',
            name_en: 'Barguna',
            upazilas: [
                { id: 'u1', name_bn: 'বরগুনা সদর', name_en: 'Barguna Sadar' },
                { id: 'u2', name_bn: 'আমতলী', name_en: 'Amtali' },
            ],
        },
    ],
};
const answer = (status: number, body: unknown) =>
    vi
        .spyOn(globalThis, 'fetch')
        .mockResolvedValue(new Response(JSON.stringify(body), { status }));

useLooks();

beforeEach(() => {
    post.mockReset();
    get.mockReset();
    signedIn({}, '/app/people/p1/emergency');
    window.history.replaceState({}, '', '/app/people/p1/emergency');
});
afterEach(() => vi.restoreAllMocks());

describe('who to call and where to go', () => {
    it('puts 999 before everything else of the page', () => {
        show();
        const links = screen
            .getByRole('main')
            .querySelectorAll<HTMLAnchorElement>('a[href]');

        expect(links[0]).toHaveAttribute('href', 'tel:999');
    });

    it('dials digits only and gives the map the place of the hospital and nothing else', () => {
        show();

        expect(screen.getByRole('link', { name: /16263/ })).toHaveAttribute(
            'href',
            'tel:16263',
        );
        expect(
            screen.getByRole('link', { name: /Call Barguna Hospital/ }),
        ).toHaveAttribute('href', 'tel:01712345678');
        const map = screen.getByRole('link', {
            name: t('help.map_of', { name: 'Barguna Hospital' }),
        });
        expect(map).toHaveAttribute(
            'href',
            'https://www.google.com/maps/search/?api=1&query=22.15%2C90.11',
        );
        // The address of this page holds the id of a person: the map never hears it.
        expect(map).toHaveAttribute('rel', 'noopener noreferrer');
    });

    it('says when a place has no hospital on the list, and when no place is known', () => {
        const { unmount } = show({ help: { ...page.help, hospitals: [] } });
        expect(screen.getByText(t('help.no_hospitals'))).toBeVisible();
        unmount();

        show({ help: { ...page.help, hospitals: [] }, place: null });
        expect(screen.getByText(t('help.pick_place'))).toBeVisible();
        expect(screen.queryByText(/Barguna/)).toBeNull();
    });
});

describe('another place', () => {
    it('asks for the hospitals of that place only and keeps the rest of the page', async () => {
        answer(200, areas);
        show();
        await userEvent.click(
            screen.getByRole('button', { name: t('emergency.other_place') }),
        );
        await userEvent.selectOptions(
            await screen.findByLabelText(t('emergency.district')),
            'd1',
        );
        await userEvent.selectOptions(
            screen.getByLabelText(t('emergency.upazila')),
            'u2',
        );
        await userEvent.click(
            screen.getByRole('button', { name: t('emergency.show') }),
        );

        const [url, data, options] = get.mock.calls[0];
        expect(url).toBe('/app/people/p1/emergency');
        expect(data).toEqual({ upazila: 'u2' });
        // `leftUrl` is given once, right after the tick: asked again it would be gone.
        expect(options).toMatchObject({
            only: ['help', 'place'],
            preserveState: true,
        });

        act(() => {
            expect(options?.onNetworkError?.(new Error('down'))).toBe(false);
            options?.onFinish?.({} as never);
        });
        expect(screen.getByText(t('emergency.place_failed'))).toBeVisible();
        expect(screen.getByText('Barguna Hospital')).toBeVisible();
    });

    it('keeps the numbers when the session has ended, and says that another place needs a sign-in', async () => {
        answer(200, areas);
        show();
        await userEvent.click(
            screen.getByRole('button', { name: t('emergency.other_place') }),
        );
        await userEvent.selectOptions(
            await screen.findByLabelText(t('emergency.district')),
            'd1',
        );
        await userEvent.selectOptions(
            screen.getByLabelText(t('emergency.upazila')),
            'u2',
        );
        await userEvent.click(
            screen.getByRole('button', { name: t('emergency.show') }),
        );
        const options = get.mock.calls[0][2]!;
        const cancel = vi.fn(() => options.onFinish?.({} as never));
        const forget = vi.spyOn(router, 'clearHistory');
        forget.mockClear();
        options.onCancelToken?.({ cancel });

        await act(async () => {
            await http.processResponse({
                status: 200,
                headers: { 'x-inertia': 'true' },
                data: JSON.stringify({ component: 'patient/auth/sign-in' }),
            });
        });

        expect(cancel).toHaveBeenCalledTimes(1);
        expect(forget).toHaveBeenCalledTimes(1);
        expect(screen.getByText(t('emergency.session_over'))).toBeVisible();
        expect(screen.queryByText(t('emergency.place_failed'))).toBeNull();
        expect(screen.getByText('Barguna Hospital')).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Sign in again' }),
        ).toHaveAttribute('href', '/app/people/p1/emergency');
    });

    it('says so when the list of places does not come, and lets the person try again', async () => {
        answer(429, {});
        show();
        await userEvent.click(
            screen.getByRole('button', { name: t('emergency.other_place') }),
        );

        expect(
            await screen.findByText(t('emergency.areas_failed')),
        ).toBeVisible();
        expect(
            screen.getByRole('button', { name: t('emergency.try_again') }),
        ).toBeEnabled();
    });
});

describe('the way home', () => {
    it('writes "I am safe" once for a double press', async () => {
        show();
        await userEvent.dblClick(
            screen.getByRole('button', { name: t('emergency.safe') }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            page.leftUrl,
            { to: 'left' },
        ]);
    });

    it('keeps nobody here when that does not reach us', async () => {
        show();
        await userEvent.click(
            screen.getByRole('button', { name: t('emergency.safe') }),
        );
        const options = post.mock.calls[0][2] as VisitOptions;
        act(() => {
            expect(options.onNetworkError?.(new Error('down'))).toBe(false);
            options.onFinish?.({} as never);
        });

        expect(
            screen.getByRole('link', { name: t('emergency.home') }),
        ).toHaveAttribute('href', '/app');
    });

    it('is a plain link for somebody who only looks', () => {
        show({ leftUrl: null });

        expect(
            screen.getByRole('link', { name: t('emergency.home') }),
        ).toHaveAttribute('href', '/app');
        expect(
            screen.queryByRole('button', { name: t('emergency.safe') }),
        ).toBeNull();
    });
});

it.each(looks)('has no accessibility fault in %s %s', async (locale, theme) => {
    wear(theme);
    const { container } = renderKit(<BookingEmergency {...page} />, { locale });

    await expectNoAxeViolations(container);
});

describe('the numbers as a person here reads them', () => {
    const withNumbers = (digits: 'latin' | 'bangla') => {
        signedIn(
            {
                prefs: {
                    locale: 'en',
                    locales: ['bn', 'en'],
                    digits,
                    number_grouping: 'lakh',
                    large_text: false,
                    low_data: false,
                    theme: 'light',
                },
            },
            '/app/people/p1/emergency',
        );
        show({
            help: {
                ...page.help,
                hospitals: [
                    { ...page.help.hospitals[0], phone: '+8801712345678' },
                ],
            },
        });
    };
    const callHospital = () =>
        screen
            .getAllByRole('link')
            .find((one) => one.getAttribute('href') === 'tel:+8801712345678')!;

    it('shows the number of a hospital in the local form, and dials the whole one', () => {
        withNumbers('latin');

        expect(callHospital()).toHaveTextContent('01712-345678');
        expect(callHospital()).toHaveAccessibleName(/01712-345678$/);
        expect(document.body).not.toHaveTextContent('+880');
    });

    it('uses Bangla digits where the page does, and 999 stays 999', () => {
        withNumbers('bangla');

        expect(callHospital()).toHaveTextContent('০১৭১২-৩৪৫৬৭৮');
        expect(document.body).toHaveTextContent('১৬২৬৩');
        expect(document.body).toHaveTextContent('999');
        expect(document.body).not.toHaveTextContent('৯৯৯');
    });
});

describe('a session that ends while somebody reads or calls', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it('opens no window over the numbers, neither before the end nor after it', () => {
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
            '/app/people/p1/emergency',
        );
        show();

        for (const minutes of [29, 2, 600]) {
            act(() => {
                vi.advanceTimersByTime(minutes * 60_000);
            });

            expect(screen.queryByRole('dialog')).toBeNull();
            // By role: what lies behind an open window has no role for a screen reader.
            expect(
                screen
                    .getAllByRole('link')
                    .map((one) => one.getAttribute('href')),
            ).toEqual(expect.arrayContaining(['tel:999', 'tel:16263']));
        }
    });
});

describe('a duty doctor, after 999', () => {
    const talk = () =>
        screen.queryByRole('link', {
            name: w('en', 'booking_find.emergency.doctor_now'),
        });

    it('offers one only when the server gives the address, and below the numbers', () => {
        const { unmount } = show();

        expect(talk()).toBeNull();
        unmount();
        show({ doctorNowUrl: '/app/people/p1/instant' });
        expect(talk()).toHaveAttribute('href', '/app/people/p1/instant');
        const call = screen
            .getAllByRole('link')
            .find((one) => one.getAttribute('href') === 'tel:999')!;
        expect(
            call.compareDocumentPosition(talk()!) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
    });
});
