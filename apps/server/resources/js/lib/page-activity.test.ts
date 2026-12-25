// Work that goes on without a visit (a film on its way, plan-WP-23 decision 1) keeps a page signed in only while somebody was at
// it in the last hour: a page left alone on a shared computer must end, however long the film takes.
import { fireEvent } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { ACTIVITY_EVENT, workWithoutVisit } from './page-activity';

const said = vi.fn();

beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();
    fireEvent.keyDown(document.body);
    window.addEventListener(ACTIVITY_EVENT, said);
});

afterEach(() => {
    window.removeEventListener(ACTIVITY_EVENT, said);
    vi.useRealTimers();
});

describe('workWithoutVisit', () => {
    it('counts as activity, there and here, for an hour after a touch', () => {
        vi.advanceTimersByTime(60 * 60_000 - 1);
        const work = workWithoutVisit();

        expect(work.headers).toEqual({});
        expect(said).not.toHaveBeenCalled();
        work.taken();
        expect(said).toHaveBeenCalledTimes(1);
    });

    it('counts nowhere after that', () => {
        vi.advanceTimersByTime(60 * 60_000);
        const work = workWithoutVisit();

        expect(work.headers).toEqual({ 'X-Dorodi-Poll': '1' });
        work.taken();
        expect(said).not.toHaveBeenCalled();
    });

    it('says the same here as it told the server, also when the hour ends on the way', () => {
        vi.advanceTimersByTime(60 * 60_000 - 1);
        const counted = workWithoutVisit();
        vi.advanceTimersByTime(1);
        const notCounted = workWithoutVisit();
        fireEvent.keyDown(document.body);

        notCounted.taken();
        expect(said).not.toHaveBeenCalled();
        counted.taken();
        expect(said).toHaveBeenCalledTimes(1);
    });

    it.each(['keyDown', 'pointerDown', 'touchStart', 'wheel'] as const)(
        '%s is a touch, also when the element keeps it to itself',
        (touch) => {
            const box = document.body.appendChild(
                document.createElement('div'),
            );
            box.addEventListener(touch.toLowerCase(), (event) =>
                event.stopPropagation(),
            );
            vi.advanceTimersByTime(2 * 60 * 60_000);
            expect(workWithoutVisit().headers).not.toEqual({});

            fireEvent[touch](box);
            expect(workWithoutVisit().headers).toEqual({});
            box.remove();
        },
    );
});
