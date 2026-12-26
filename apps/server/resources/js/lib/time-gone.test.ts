import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { countFromNow } from './time-gone';

const MINUTE = 60_000;
let date = 0;
let steady = 0;

beforeEach(() => {
    date = Date.parse('2026-12-26T12:00:00Z');
    steady = 5_000;
    vi.spyOn(Date, 'now').mockImplementation(() => date);
    vi.spyOn(performance, 'now').mockImplementation(() => steady);
});

afterEach(() => {
    vi.restoreAllMocks();
});

it.each([
    ['both clocks are right', 2 * MINUTE, 2 * MINUTE, 2 * MINUTE],
    [
        'the clock of the device is set back',
        -60 * MINUTE,
        2 * MINUTE,
        2 * MINUTE,
    ],
    [
        'the clock of the device is set forward',
        60 * MINUTE,
        2 * MINUTE,
        60 * MINUTE,
    ],
    [
        'the device slept and its steady clock stood still',
        30 * MINUTE,
        0,
        30 * MINUTE,
    ],
    ['both stand still or go back', -MINUTE, 0, 0],
])('gives the time that has gone when %s', (_when, byDate, bySteady, gone) => {
    const since = countFromNow();
    date += byDate;
    steady += bySteady;

    expect(since()).toBe(gone);
});
