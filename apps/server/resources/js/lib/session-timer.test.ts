// The idle clock of the session timeout dialog (plan-WP-07 decision 27, R28): it warns 120 s
// before the end, ticks during the warning, ends on time, restarts on activity and catches up
// after a sleeping tab.
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { createSessionTimer } from './session-timer';

function setup(idleMinutes = 30, warnBeforeSeconds = 120) {
    const onWarn = vi.fn();
    const onTick = vi.fn();
    const onExpire = vi.fn();
    const timer = createSessionTimer({
        idleMinutes,
        warnBeforeSeconds,
        onWarn,
        onTick,
        onExpire,
    });

    return { timer, onWarn, onTick, onExpire };
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-15T04:00:00Z'));
});

afterEach(() => {
    vi.useRealTimers();
});

describe('createSessionTimer', () => {
    it('stays quiet until 120 seconds before the end, then warns once', () => {
        const { timer, onWarn, onExpire } = setup();
        timer.start();

        vi.advanceTimersByTime(28 * 60_000 - 1);
        expect(onWarn).not.toHaveBeenCalled();
        expect(timer.phase()).toBe('idle');

        vi.advanceTimersByTime(1);
        expect(onWarn).toHaveBeenCalledTimes(1);
        expect(onWarn).toHaveBeenCalledWith(120);
        expect(timer.phase()).toBe('warning');
        expect(onExpire).not.toHaveBeenCalled();
    });

    it('ticks every second during the warning and ends exactly at the idle limit', () => {
        const { timer, onWarn, onTick, onExpire } = setup();
        timer.start();

        vi.advanceTimersByTime(28 * 60_000);
        vi.advanceTimersByTime(1000);
        expect(onTick).toHaveBeenLastCalledWith(119);
        vi.advanceTimersByTime(60_000);
        expect(onTick).toHaveBeenLastCalledWith(59);
        expect(timer.secondsLeft()).toBe(59);

        vi.advanceTimersByTime(59_000);
        expect(onExpire).toHaveBeenCalledTimes(1);
        expect(timer.phase()).toBe('expired');
        expect(timer.secondsLeft()).toBe(0);
        expect(onWarn).toHaveBeenCalledTimes(1);

        vi.advanceTimersByTime(10 * 60_000);
        expect(onExpire).toHaveBeenCalledTimes(1);
    });

    it('activity restarts the full idle time and closes the warning', () => {
        const { timer, onWarn, onExpire } = setup();
        timer.start();

        vi.advanceTimersByTime(29 * 60_000);
        expect(timer.phase()).toBe('warning');

        timer.reset();
        expect(timer.phase()).toBe('idle');
        expect(timer.secondsLeft()).toBe(30 * 60);

        vi.advanceTimersByTime(27 * 60_000);
        expect(onWarn).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(60_000);
        expect(onWarn).toHaveBeenCalledTimes(2);
        expect(onExpire).not.toHaveBeenCalled();
    });

    it('a reset after the end does not bring the session back', () => {
        const { timer, onExpire } = setup(1);
        timer.start();

        vi.advanceTimersByTime(60_000);
        expect(onExpire).toHaveBeenCalledTimes(1);

        timer.reset();
        expect(timer.phase()).toBe('expired');
        vi.advanceTimersByTime(5 * 60_000);
        expect(onExpire).toHaveBeenCalledTimes(1);
    });

    it('a tab that slept past the end expires on its next wake', () => {
        const { timer, onExpire } = setup(30);
        timer.start();

        // The clock jumps (the laptop slept); the pending timer fires late, once.
        vi.setSystemTime(new Date('2026-12-15T05:00:00Z'));
        vi.advanceTimersByTime(28 * 60_000);
        expect(onExpire).toHaveBeenCalledTimes(1);
    });

    it('a limit shorter than the warning warns at once', () => {
        const { timer, onWarn } = setup(1, 120);
        timer.start();

        expect(onWarn).toHaveBeenCalledWith(60);
    });

    it('goes on after the end with the seconds the server still has', () => {
        const { timer, onWarn, onExpire } = setup(30);
        timer.start();
        vi.advanceTimersByTime(30 * 60_000);
        expect(onExpire).toHaveBeenCalledTimes(1);

        timer.start(10 * 60);
        expect(timer.phase()).toBe('idle');
        expect(timer.secondsLeft()).toBe(600);
        vi.advanceTimersByTime(8 * 60_000);
        expect(onWarn).toHaveBeenCalledTimes(2);
        vi.advanceTimersByTime(2 * 60_000);
        expect(onExpire).toHaveBeenCalledTimes(2);
    });

    it('never runs longer than the idle limit', () => {
        const { timer } = setup(30);
        timer.start(99_999);

        expect(timer.secondsLeft()).toBe(30 * 60);
    });

    it('stop() cancels every timer', () => {
        const { timer, onWarn, onExpire } = setup(30);
        timer.start();
        timer.stop();

        vi.advanceTimersByTime(60 * 60_000);
        expect(onWarn).not.toHaveBeenCalled();
        expect(onExpire).not.toHaveBeenCalled();
    });
});
