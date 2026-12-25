// The one promise that no stand-in for the router can prove: an answer that would put the sign-in page over
// the numbers is not shown. So this runs the real client of Inertia, and only the line itself is made up.
import { http, router } from '@inertiajs/core';
import { act, renderHook, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { useBookingVisit } from './use-booking-visit';

const HERE = '/app/people/p1/emergency';
const client = http.getClient();
const swap = vi.fn(async () => {});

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
    router.init({
        initialPage: pageOf('patient/booking/emergency', HERE),
        resolveComponent: (name: string) => Promise.resolve(name as never),
        swapComponent: swap as never,
    });
    await waitFor(() => expect(swap).toHaveBeenCalled());
    swap.mockClear();
});
afterEach(() => http.setClient(client));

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
