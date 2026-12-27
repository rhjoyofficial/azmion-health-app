// The idle clock behind the session timeout dialog (AD-02 / DC-32, plan-WP-07 decision 27, R28).
// The server owns the real limit (`sessions.staff_idle_minutes` / `patient_web_idle_minutes`);
// this clock only paces the warning: it warns `warnBeforeSeconds` before the end and says when the
// end has come. The deadline is a wall-clock time, so a sleeping laptop or a throttled tab still
// warns or ends at the right moment when it wakes (the next tick reads the clock again).
// Activity (a navigation, a form POST, the "Stay signed in" button) calls `reset()`.

export type SessionTimerPhase = 'idle' | 'warning' | 'expired';

export type SessionTimerOptions = {
    /** The server's idle limit in minutes. */
    idleMinutes: number;
    /** Seconds before the end when the warning opens (120, decision 27). */
    warnBeforeSeconds: number;
    /** Called once when the warning opens, with the whole seconds left. */
    onWarn: (secondsLeft: number) => void;
    /** Called every second while the warning is open, with the whole seconds left. */
    onTick?: (secondsLeft: number) => void;
    /** Called once when the time is up. */
    onExpire: () => void;
    /** Milliseconds since 1970; injectable for tests. */
    now?: () => number;
};

export type SessionTimer = {
    /** Starts (or restarts) the clock from now, also after the end; with the seconds the server still has, when it said them. */
    start: (seconds?: number) => void;
    /** Activity: the full idle time starts again, the warning closes. Ignored once expired. */
    reset: () => void;
    /** The session is over although the clock still ran: the server said so. `start` begins again. */
    end: () => void;
    /** Stops every timer (unmount). */
    stop: () => void;
    /** Whole seconds until the end (0 once expired). */
    secondsLeft: () => number;
    phase: () => SessionTimerPhase;
};

const TICK_MS = 1000;

export function createSessionTimer(options: SessionTimerOptions): SessionTimer {
    const now = options.now ?? (() => Date.now());
    const idleMs = Math.max(0, options.idleMinutes) * 60_000;
    const warnMs = Math.min(
        Math.max(0, options.warnBeforeSeconds) * 1000,
        idleMs,
    );

    let deadline = 0;
    let phase: SessionTimerPhase = 'idle';
    let timer: ReturnType<typeof setTimeout> | null = null;

    const clear = () => {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    };

    const secondsLeft = () => Math.max(0, Math.ceil((deadline - now()) / 1000));

    // One timer at a time: until the warning, sleep to the warning moment; during the warning,
    // tick once a second. Each wake reads the clock, so a late wake catches up at once.
    const schedule = () => {
        clear();

        const left = deadline - now();

        if (left <= 0) {
            phase = 'expired';
            options.onExpire();

            return;
        }

        if (left <= warnMs) {
            if (phase !== 'warning') {
                phase = 'warning';
                options.onWarn(secondsLeft());
            } else {
                options.onTick?.(secondsLeft());
            }

            timer = setTimeout(schedule, Math.min(TICK_MS, left));

            return;
        }

        phase = 'idle';
        timer = setTimeout(schedule, left - warnMs);
    };

    const start = (seconds?: number) => {
        deadline =
            now() +
            (seconds === undefined ? idleMs : Math.min(seconds * 1000, idleMs));
        phase = 'idle';
        schedule();
    };

    return {
        start,
        reset: () => {
            if (phase !== 'expired') {
                start();
            }
        },
        end: () => {
            clear();
            phase = 'expired';
        },
        stop: clear,
        secondsLeft,
        phase: () => phase,
    };
}
