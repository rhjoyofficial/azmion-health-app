// The one promise that no stand-in for the router can prove: an answer that would put the sign-in page over
// the numbers is not shown. So this runs the real client of Inertia, and only the line itself is made up.
import { http, router } from '@inertiajs/core';
import { act, renderHook, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { playServer, playedFailure } from '@/kit/test/played-server';
// It starts lib/forget-history.ts and lib/who-asked.ts, as in the app.
import '@/kit/theme/kit-root';
import { useBookingVisit } from './use-booking-visit';

// The whole client is the real one here, also in the hook.
vi.unmock('@inertiajs/react');

const HERE = '/app/people/p1/emergency';
const client = http.getClient();
const swap = vi.fn(async () => {});
/** The key that makes the earlier pages of this tab readable (Inertia keeps it in the session storage). */
const KEY = 'historyKey';
const readable = () => window.sessionStorage.getItem(KEY) !== null;

function pageOf(component: string, url: string) {
    return {
        component,
        url,
        props: { errors: {} },
        version: 'v1',
        flash: {},
        rescuedProps: [],
    } as never;
}

function answerWith(component: string, url: string) {
    http.setClient({
        request: () =>
            http.processResponse({
                status: 200,
                headers: { 'x-inertia': 'true' },
                data: JSON.stringify(pageOf(component, url)),
            }),
    });
}

beforeEach(async () => {
    window.history.replaceState({}, '', HERE);
    window.sessionStorage.setItem(KEY, '[1]');
    router.init({
        initialPage: pageOf('patient/booking/emergency', HERE),
        resolveComponent: (name: string) => Promise.resolve(name as never),
        swapComponent: swap as never,
    });
    await waitFor(() => expect(swap).toHaveBeenCalled());
    swap.mockClear();
});
afterEach(() => {
    vi.unstubAllGlobals();
    http.setClient(client);
});

it('shows no sign-in page in place of the numbers, and says why', async () => {
    answerWith('patient/auth/sign-in', '/app/sign-in');
    const { result } = renderHook(() => useBookingVisit());

    act(() => {
        router.get(
            HERE,
            { upazila: 'u2' },
            result.current.options({}, { staysAtSignIn: true }),
        );
    });

    await waitFor(() => expect(result.current.failure).toBe('session'));
    await waitFor(() => expect(result.current.busy).toBe(false));
    expect(swap).not.toHaveBeenCalled();
    expect(window.location.pathname).toBe(HERE);
});

// The answer that is held back told the browser to forget the earlier pages (Inertia::clearHistory()).
it('leaves no earlier page readable for the Back button when the session has ended', async () => {
    answerWith('patient/auth/sign-in', '/app/sign-in');
    const { result } = renderHook(() => useBookingVisit());

    act(() => {
        router.get(
            HERE,
            {},
            result.current.options({}, { staysAtSignIn: true }),
        );
    });

    await waitFor(() => expect(result.current.failure).toBe('session'));
    expect(readable()).toBe(false);
});

it('forgets the earlier pages also when the visit does not count any more', async () => {
    const { result } = renderHook(() => useBookingVisit());

    act(() => {
        result.current.options({}, { staysAtSignIn: true });
        result.current.options();
    });
    await act(async () => {
        await http.processResponse({
            status: 200,
            headers: { 'x-inertia': 'true' },
            data: JSON.stringify(
                pageOf('patient/auth/sign-in', '/app/sign-in'),
            ),
        });
    });

    expect(readable()).toBe(false);
    expect(result.current.failure).toBeNull();
});

// The time was held, and the page behind it is over a limit: "too many tries" would be said about something that is done.
it('a limit of the page behind a write is a failure that nobody knows more about', async () => {
    playServer(() => ({ status: 429, isAfterRedirect: true }));
    const { result } = renderHook(() => useBookingVisit());

    act(() => {
        router.post(HERE, {}, result.current.options());
    });

    await waitFor(() => expect(result.current.failure).toBe('server'));
});

// A form sent after the cookies of the session are gone is refused with 419, and the page stays.
it.each([
    [401, false],
    [419, false],
    [429, true],
    [500, true],
])(
    'a refusal %i that stays on the page leaves the earlier pages readable: %s',
    async (status, stays) => {
        // The real client: it hands a refusal on as an error, not as an answer.
        playServer(() => ({ status }));
        const { result } = renderHook(() => useBookingVisit());

        act(() => {
            router.post(HERE, {}, result.current.options());
        });

        await waitFor(() => expect(result.current.failure).not.toBeNull());
        expect(readable()).toBe(stays);
        expect(swap).not.toHaveBeenCalled();
    },
);

it.each([
    ['the place that was asked for', 'patient/booking/emergency', true],
    ['the sign-in page after any other visit', 'patient/auth/sign-in', false],
])('shows %s', async (_what, component, staysAtSignIn) => {
    answerWith(component, HERE);
    const { result } = renderHook(() => useBookingVisit());

    act(() => {
        router.get(HERE, {}, result.current.options({}, { staysAtSignIn }));
    });

    await waitFor(() => expect(swap).toHaveBeenCalledTimes(1));
    expect(result.current.failure).toBeNull();
});

// The hole in the tests above (WALK-W12A-2, finding A): with debug off the server answers a failed write with ANOTHER page, and
// Inertia shows it. The danger questions and the picked time would be gone, and 999 with them.
it.each([500, 503, 502, 504])(
    'a write that fails with %i keeps the page and says so',
    async (status) => {
        playServer((asked, headers) =>
            playedFailure(asked, headers, pageOf('error', HERE), status),
        );
        const { result } = renderHook(() => useBookingVisit());

        act(() => {
            router.post(
                HERE,
                {},
                result.current.options({ headers: { 'X-Other': 'kept' } }),
            );
        });

        await waitFor(() => expect(result.current.failure).toBe('server'));
        await waitFor(() => expect(result.current.busy).toBe(false));
        expect(swap).not.toHaveBeenCalled();
    },
);

it('keeps the other headers of the visit', () => {
    const { result } = renderHook(() => useBookingVisit());

    act(() => {
        expect(
            result.current.options({ headers: { 'X-Other': 'kept' } }).headers,
        ).toEqual({ 'X-Other': 'kept' });
    });
});
