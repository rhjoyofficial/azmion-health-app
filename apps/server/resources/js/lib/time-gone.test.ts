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

/** What each clock moves by between two looks of the page. */
const LOOK = 15_000;
const right = (looks: number): [number, number][] =>
    Array.from({ length: looks }, () => [LOOK, LOOK]);

// The page looks every few seconds, so two faults fall into two looks. By their totals alone one would hide the other.
it.each([
    [
        'the clock is set back and the device sleeps later',
        [...right(4), [-60 * MINUTE, LOOK], [30 * MINUTE, 0], ...right(4)],
        (8 + 1) * LOOK + 30 * MINUTE,
    ],
    [
        'the device sleeps and the clock is set back later',
        [...right(4), [30 * MINUTE, 0], [-60 * MINUTE, LOOK], ...right(4)],
        (8 + 1) * LOOK + 30 * MINUTE,
    ],
] as [string, [number, number][], number][])(
    'gives all the time that has gone when %s',
    (_when, steps, gone) => {
        const since = countFromNow();

        for (const [byDate, bySteady] of steps) {
            date += byDate;
            steady += bySteady;
            since();
        }

        expect(since()).toBe(gone);
    },
);

it('gives too much and never too little when the clock is set back and then right again', () => {
    const since = countFromNow();

    for (const [byDate, bySteady] of [
        ...right(2),
        [-60 * MINUTE, LOOK],
        [60 * MINUTE, LOOK],
    ]) {
        date += byDate;
        steady += bySteady;
        since();
    }

    expect(since()).toBeGreaterThanOrEqual(4 * LOOK);
});

it('stays right over eight hours of looks, with clocks that round', () => {
    const start = date;
    const since = countFromNow();
    let truth = 0;

    for (let look = 0; look < 1920; look++) {
        truth += LOOK + 0.4;
        date = start + Math.floor(truth);
        steady = 5_000 + truth;
        since();
    }

    expect(Math.abs(since() - truth)).toBeLessThan(2_000);
});
