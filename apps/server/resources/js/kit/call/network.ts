// Is the line strong enough for a picture (plan-WP-16 decision 15)? Pure counting, one sample a second; kit/call/line.ts takes the samples.
//
// The sound wins, in both directions: a weak way down for 3 seconds and the received picture goes off; a weak way up for 8 seconds and
// our own goes off. After 20 good seconds the page OFFERS the picture and does not switch it on: a line that is strong without a picture
// may be weak again with one.

export const WEAK_DOWN_SECONDS = 3;
export const WEAK_UP_SECONDS = 8;
export const GOOD_SECONDS = 20;

/** More lost than this many in a thousand is weak. The doubled sound packets still carry the voice then. */
const LOST_OF_THOUSAND = 80;
/** A question and its answer take longer: people talk into each other. */
const SLOW_MS = 900;

/** Counters of the browser, which only grow. */
export type Counters = {
    received: number;
    receivedLost: number;
    receivedBytes: number;
    sentBytes: number;
};

export type Sample = Counters & {
    at: number;
    /** What the other side says of our packets, 0 to 1; null: it has said nothing yet. */
    sentLostShare: number | null;
    /** There and back, in milliseconds. */
    delayMs: number | null;
    /** The browser made our picture smaller because the line is weak. */
    isHeldBack: boolean;
    /** The call server stopped sending us a picture: our line is too small for it. */
    isPaused: boolean;
};

export type Picture = 'on' | 'off' | 'offered';

export type Verdict = {
    /** The pictures of the others. */
    down: Picture;
    /** Our own picture. */
    up: Picture;
};

type Way = { picture: Picture; weak: number; good: number };

const START: Way = { picture: 'on', weak: 0, good: 0 };

function step(
    way: Way,
    isWeak: boolean,
    seconds: number,
    after: number,
): Way {
    const weak = isWeak ? way.weak + seconds : 0;
    const good = isWeak ? 0 : way.good + seconds;

    if (way.picture === 'on') {
        return weak >= after
            ? { picture: 'off', weak: 0, good: 0 }
            : { picture: 'on', weak, good };
    }

    if (isWeak) {
        return { picture: 'off', weak, good: 0 };
    }

    return { picture: good >= GOOD_SECONDS ? 'offered' : 'off', weak, good };
}

/** Lost of a thousand between two samples; null: nothing came. */
export function lostOfThousand(before: Counters, now: Counters): number | null {
    const lost = Math.max(0, now.receivedLost - before.receivedLost);
    const all = Math.max(0, now.received - before.received) + lost;

    return all === 0 ? null : Math.round((lost * 1000) / all);
}

export class NetworkJudge {
    private down = START;
    private up = START;
    private last: Sample | null = null;

    /** The verdict after this sample. */
    take(sample: Sample): Verdict {
        const before = this.last;
        this.last = sample;

        if (before !== null) {
            // A phone that slept says nothing about its line: a long gap counts as one second.
            const passed = (sample.at - before.at) / 1000;
            const seconds = passed > 0 && passed <= 3 ? passed : 1;
            const lost = lostOfThousand(before, sample) ?? 0;
            const isSlow = (sample.delayMs ?? 0) > SLOW_MS;

            this.down = step(
                this.down,
                sample.isPaused || lost > LOST_OF_THOUSAND || isSlow,
                seconds,
                WEAK_DOWN_SECONDS,
            );
            this.up = step(
                this.up,
                sample.isHeldBack ||
                    (sample.sentLostShare ?? 0) * 1000 > LOST_OF_THOUSAND ||
                    isSlow,
                seconds,
                WEAK_UP_SECONDS,
            );
        }

        return this.verdict();
    }

    /** Somebody took the offer, or wants the picture in spite of the line: it is on, and judged from the beginning. */
    switchOn(way: 'down' | 'up'): Verdict {
        this[way] = START;

        return this.verdict();
    }

    verdict(): Verdict {
        return { down: this.down.picture, up: this.up.picture };
    }
}
