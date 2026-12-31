// Several films of one call beside each other (plan-WP-16 decision 30): each has its own place on the clock of the call. The film of the
// doctor leads, the others follow it; where nobody was there, the clock runs on by itself.
export type Placed = { offsetMs: number; durationMs: number };

/** How far a film may run off before it is set right: less is not heard, and setting it right is heard. */
const MAY_DRIFT_MS = 250;

export const lengthOf = (films: Placed[]): number =>
    Math.max(0, ...films.map((film) => film.offsetMs + film.durationMs));

/** Where this film stands at this moment of the call; null: it has not begun, or is over. */
export const placeIn = (film: Placed, at: number): number | null =>
    at >= film.offsetMs && at < film.offsetMs + film.durationMs
        ? at - film.offsetMs
        : null;

/** The first film that runs at this moment: they come sorted, the doctor first. */
export const leaderAt = (films: Placed[], at: number): number =>
    films.findIndex((film) => placeIn(film, at) !== null);

export const isOff = (isMs: number, shouldMs: number): boolean =>
    Math.abs(isMs - shouldMs) > MAY_DRIFT_MS;

/** 3:05, or 1:02:05. */
export function clockOf(ms: number): string {
    const all = Math.max(0, Math.floor(ms / 1000));
    const two = (n: number) => String(n).padStart(2, '0');
    const [hours, minutes, seconds] = [
        Math.floor(all / 3600),
        Math.floor(all / 60) % 60,
        all % 60,
    ];

    return hours > 0
        ? `${hours}:${two(minutes)}:${two(seconds)}`
        : `${minutes}:${two(seconds)}`;
}
