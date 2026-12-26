// Back in the tab after a while: the list is asked again, whatever the clock of the device does meanwhile (second walk, N1).
import { router } from '@inertiajs/react';
import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { useListCheck } from './share-check';

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const HOUR = 3_600_000;
let hidden = false;

function showTab(shown: boolean) {
    hidden = !shown;
    act(() => {
        document.dispatchEvent(new Event('visibilitychange'));
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
    hidden = false;
    vi.spyOn(document, 'hidden', 'get').mockImplementation(() => hidden);
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

it.each([
    ['two minutes away', 120_000, 0, 1],
    ['two minutes away and the clock set back', 120_000, -HOUR, 1],
    ['asleep, so only the clock has moved', 0, HOUR, 1],
    ['half a minute away', 30_000, 0, 0],
    ['half a minute away and the clock set back', 30_000, -HOUR, 0],
])('%s', (_what, away, moved, times) => {
    renderHook(() => useListCheck('people'));
    showTab(false);
    vi.advanceTimersByTime(away);
    vi.setSystemTime(Date.now() + moved);
    showTab(true);

    expect(reload).toHaveBeenCalledTimes(times);
});
