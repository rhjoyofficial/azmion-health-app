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

    // "Back" of the browser: Inertia draws the page from the history, with the time of the server as it was then.
    it('goes on, and not from the beginning, when the page comes back with its old props', () => {
        const old = '2027-01-15T06:00:07.000Z';
        const view = renderKit(<HoldClock payBy={payBy} serverNow={old} />);
        pass(60);
        view.unmount();
        pass(120);
        renderKit(<HoldClock payBy={payBy} serverNow={old} />);

        expect(screen.getByRole('timer')).toHaveTextContent('6:53');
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

    it('names the day and the time while more than an hour is left, and counts after that', () => {
        renderKit(
            <HoldClock payBy="2027-01-15T17:30:00Z" serverNow={serverNow} />,
        );
        expect(screen.queryByRole('timer')).toBeNull();
        expect(screen.getByText('Pay until 15/01/2027 11:30 pm')).toBeVisible();
        pass(10.5 * 3600 + 1);

        expect(screen.getByRole('timer')).toHaveTextContent('59:59');
    });
});
