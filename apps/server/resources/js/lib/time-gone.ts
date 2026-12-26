// How long ago something was, for a page that must act in time. No clock of a browser is right alone: the date moves when somebody
// sets the clock of the device, and performance.now() stands still on some devices while they sleep. The larger of the two is
// taken: too early only means that the server is asked too early.

/** Starts to count now. Gives a function that says how many milliseconds have gone since, never less than none. */
export function countFromNow(): () => number {
    const date = Date.now();
    const steady = performance.now();

    return () => Math.max(0, Date.now() - date, performance.now() - steady);
}
