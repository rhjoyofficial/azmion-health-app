// How long ago something was, for a page that must act in time. No clock of a browser is right alone: the date moves when somebody
// sets the clock of the device, and performance.now() stands still on some devices while they sleep. So both are read, and at every
// look the larger step of the two counts: a page that looks often sees one fault at a time. Too much only means that the server is
// asked too early.
//
// lib/server-clock.ts errs the other way and counts with performance.now() alone: there too much would let a share end too late.
// Do not make one of the two.

/** Starts to count now. Gives a function that says how many milliseconds have gone since. Call it often: each call is a look. */
export function countFromNow(): () => number {
    let date = Date.now();
    let steady = performance.now();
    let gone = 0;

    return () => {
        const [newDate, newSteady] = [Date.now(), performance.now()];
        gone += Math.max(0, newDate - date, newSteady - steady);
        [date, steady] = [newDate, newSteady];

        return gone;
    };
}
