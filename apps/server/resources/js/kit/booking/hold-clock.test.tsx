// The clock of the held time (plan-WP-12 decision 16): it counts by the server, whatever the phone thinks the time is.
import { act, screen } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { HoldClock } from './hold-clock';

const payBy = '2027-01-15T06:10:00Z';
const serverNow = '2027-01-15T06:00:00.000Z';

beforeEach(() => {
    // A phone whose clock is three hours wrong.
    vi.useFakeTimers({ now: new Date('2027-01-15T09:00:00Z') });
});

afterEach(() => vi.useRealTimers());

function pass(seconds: number): void {
    act(() => {
        vi.advanceTimersByTime(seconds * 1000);
    });
}

describe('HoldClock', () => {
    it('counts down from the time of the server and ends once', () => {
        const onOver = vi.fn();

        renderKit(
            <HoldClock payBy={payBy} serverNow={serverNow} onOver={onOver} />,
        );
        expect(screen.getByRole('timer')).toHaveTextContent('10:00');
        pass(61);
        expect(screen.getByRole('timer')).toHaveTextContent('8:59');
        pass(538);
        expect(screen.getByRole('timer')).toHaveTextContent('0:01');
        expect(onOver).not.toHaveBeenCalled();
        pass(5);
        expect(screen.queryByRole('timer')).toBeNull();
        expect(screen.getAllByText('The held time is over')).not.toHaveLength(
            0,
        );
        expect(onOver).toHaveBeenCalledTimes(1);
    });

    it('is not fooled when somebody sets the clock of the phone back', () => {
        renderKit(<HoldClock payBy={payBy} serverNow={serverNow} />);
        pass(60);
        vi.setSystemTime(new Date('2027-01-14T00:00:00Z'));
        pass(60);
        expect(screen.getByRole('timer')).toHaveTextContent('8:00');
    });

    it('goes on from what the server says next', () => {
        const view = renderKit(
            <HoldClock payBy={payBy} serverNow={serverNow} />,
        );

        pass(60);
        view.rerender(
            <HoldClock payBy={payBy} serverNow="2027-01-15T06:05:00.000Z" />,
        );
        expect(screen.getByRole('timer')).toHaveTextContent('5:00');
    });

    it('tells a screen reader at 5, 2 and 1 minute and not every second', () => {
        renderKit(<HoldClock payBy={payBy} serverNow={serverNow} />);

        const spoken = () => screen.getByRole('status').textContent;

        expect(spoken()).toBe('');
        pass(301);
        expect(spoken()).toBe('Less than 5 min left to pay');
        pass(100);
        expect(spoken()).toBe('Less than 5 min left to pay');
        pass(80);
        expect(spoken()).toBe('Less than 2 min left to pay');
        pass(60);
        expect(spoken()).toBe('Less than 1 min left to pay');
    });
});
