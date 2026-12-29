import { router } from '@inertiajs/react';
import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { useServerClock } from './server-clock';

// oxlint-disable-next-line typescript/unbound-method
const on = vi.mocked(router.on);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const NOON = '2026-12-24T06:00:00+00:00';
const DAY = 24 * 60 * 60 * 1000;

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
});

afterEach(() => {
    vi.useRealTimers();
});

it.each([
    ['right', 0],
    ['one day ahead', DAY],
    ['one day behind', -DAY],
])('says the time of the server on a device that is %s', (_what, wrong) => {
    vi.setSystemTime(Date.parse(NOON) + wrong);
    const { result } = renderHook(() => useServerClock(NOON));
    expect(result.current().toISOString()).toBe('2026-12-24T06:00:00.000Z');

    vi.advanceTimersByTime(90_000);
    expect(result.current().toISOString()).toBe('2026-12-24T06:01:30.000Z');
});

// The other way round than lib/time-gone.ts: when in doubt a share ends too early, never too late.
it('does not follow a clock that is moved while the page is open', () => {
    vi.setSystemTime(Date.parse(NOON));
    const { result } = renderHook(() => useServerClock(NOON));
    vi.setSystemTime(Date.parse(NOON) + DAY);
    vi.advanceTimersByTime(60_000);
    expect(result.current().toISOString()).toBe('2026-12-24T06:01:00.000Z');

    vi.setSystemTime(Date.parse(NOON) - DAY);
    vi.advanceTimersByTime(60_000);
    expect(result.current().toISOString()).toBe('2026-12-24T06:02:00.000Z');
});

// Its steady clock can have stood still meanwhile.
it('asks the server for its time when somebody sees the page again', () => {
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
    const { unmount } = renderHook(() => useServerClock(NOON));
    const turn = () =>
        act(() => {
            document.dispatchEvent(new Event('visibilitychange'));
        });

    turn();
    expect(reload).not.toHaveBeenCalled();
    hidden.mockReturnValue(false);
    turn();
    expect(reload).toHaveBeenCalledTimes(1);
    expect(reload.mock.lastCall?.[0]).toMatchObject({ only: ['now'] });

    unmount();
    turn();
    expect(reload).toHaveBeenCalledTimes(1);
    hidden.mockRestore();
});

it('begins again with every new time of the server', () => {
    const { result, rerender } = renderHook(({ now }) => useServerClock(now), {
        initialProps: { now: NOON },
    });
    vi.advanceTimersByTime(90_000);
    rerender({ now: '2026-12-24T08:00:00+00:00' });

    expect(result.current().toISOString()).toBe('2026-12-24T08:00:00.000Z');
});

// The history brings the page back with the time it had when it was left.
it('asks the server for its time when the page comes back from the history', () => {
    renderHook(() => useServerClock(NOON));
    const heard = on.mock.calls
        .filter(([name]) => name === 'navigate')
        .map(([, listener]) => listener as (event: object) => void);

    act(() => heard.forEach((hear) => hear({ detail: { type: 'visit' } })));
    expect(reload).not.toHaveBeenCalled();
    act(() => heard.forEach((hear) => hear({ detail: { type: 'history' } })));
    expect(reload).toHaveBeenCalledTimes(1);
    expect(reload.mock.lastCall?.[0]).toMatchObject({ only: ['now'] });
});
