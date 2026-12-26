// The presses of a page with several forms go to the server one after the other (plan-WP-23, 23a). Beside each other they do harm: the
// browser ends the first when the second leaves, and what is saved makes the version of the second one old, so somebody would read
// "Someone else changed this" about a press of their own.
//
// `<WriteLine>` stands around the forms of a page; a form outside of one has a line for itself.
import { router } from '@inertiajs/react';
import {
    createContext,
    useContext,
    useEffect,
    useLayoutEffect,
    useReducer,
    useRef,
    useState,
} from 'react';
import type { ReactNode } from 'react';
import { requestJson } from '@/kit/admin/request-json';

/** Why a press was not sent: the one before it did not go through, the server did not answer or work, or the page was left. */
export type NotSent = 'before' | 'lost' | 'server' | 'gone';

export type Turn = {
    /** Says `end` once: did it go through? */
    start: (end: (isDone: boolean) => void) => void;
    /** It will not be sent. */
    drop: (why: NotSent) => void;
    /** It may be sent though nobody knows what became of an earlier write: the server knows this one by its key. */
    isKnown?: () => boolean;
};

export class Line {
    private waiting: Turn[] = [];
    private isRunning = false;
    private wantsPage = false;
    /** The address of the page, while nobody knows what became of a write. */
    private unsureAt: string | null = null;

    /** `draw`: the page is drawn, and then next() is called. So every turn is built from what the write before it brought. */
    constructor(private readonly draw: () => void) {}

    get isBusy(): boolean {
        return this.isRunning;
    }

    add(turn: Turn): void {
        if (this.isRunning) {
            this.waiting.push(turn);
        } else {
            this.isRunning = true;
            this.start(turn);
        }
    }

    /** Work that is no write of a form but makes the page old as well. */
    inTurn<T>(work: () => Promise<T>): Promise<T> {
        return new Promise((resolve, reject) => {
            const start: Turn['start'] = (end) => {
                void work()
                    .then(resolve, reject)
                    .finally(() => end(true));
            };
            // It is not a wish of somebody that could be out of date by now: it goes in any case.
            const again: Turn = {
                start,
                drop: () => this.add(again),
                isKnown: () => true,
            };
            this.add(again);
        });
    }

    /** Loads the page again, between two writes. */
    refresh(): void {
        this.wantsPage = true;

        if (!this.isRunning) {
            this.isRunning = true;
            this.next();
        }
    }

    /** Nobody knows what became of a write: the next one looks first how things stand. */
    beUnsure(url: string): void {
        this.unsureAt = url;
    }

    /** An answer brought the page as it is now. */
    beSure(): void {
        this.unsureAt = null;
    }

    next(): void {
        if (!this.isRunning) {
            return;
        }

        if (this.wantsPage) {
            this.wantsPage = false;
            router.reload({
                onSuccess: () => this.beSure(),
                onNetworkError: () => false,
                onFinish: this.draw,
            });

            return;
        }
        const turn = this.waiting.shift();

        if (turn === undefined) {
            this.isRunning = false;
        } else {
            this.start(turn);
        }
    }

    /** The page is left. */
    leave(): void {
        this.dropAll('gone');
        this.isRunning = false;
    }

    private start(turn: Turn): void {
        if (this.unsureAt !== null && turn.isKnown?.() !== true) {
            void this.lookFirst(this.unsureAt, turn);
        } else {
            this.go(turn);
        }
    }

    private go(turn: Turn): void {
        turn.start((isDone) => {
            if (!isDone) {
                this.dropAll('before');
            }

            if (this.wantsPage || this.waiting.length > 0) {
                this.draw();
            } else {
                this.isRunning = false;
            }
        });
    }

    /**
     * Asks whether the server works before the page is loaded: the error page would take the place of this one, with everything that
     * was typed.
     */
    private async lookFirst(url: string, turn: Turn): Promise<void> {
        const { status } = await requestJson(url, { method: 'GET' });

        // Nobody is signed in any more: the write says so itself.
        if (status === 401 || status === 419) {
            this.go(turn);

            return;
        }

        if (status === 0 || status === 429 || status >= 500) {
            turn.drop(status === 0 ? 'lost' : 'server');
            this.dropAll('before');
            this.draw();

            return;
        }
        this.unsureAt = null;
        this.wantsPage = true;
        this.waiting.unshift(turn);
        this.next();
    }

    private dropAll(why: NotSent): void {
        this.waiting.splice(0).forEach((turn) => turn.drop(why));
    }
}

const LineOfPage = createContext<Line | null>(null);

function useNewLine(): Line {
    const [round, draw] = useReducer((now: number) => now + 1, 0);
    const [line] = useState(() => new Line(draw));

    useEffect(() => line.next(), [line, round]);
    useEffect(() => () => line.leave(), [line]);

    return line;
}

export function WriteLine({ children }: { children: ReactNode }) {
    return <LineOfPage value={useNewLine()}>{children}</LineOfPage>;
}

/** What the page shows at the moment it is asked, also for a press that waited and was made on an older drawing. */
export function useNow<T>(value: T): () => T {
    const now = useRef(value);

    // Before the effect of the line: what is drawn last is what the next turn reads.
    useLayoutEffect(() => {
        now.current = value;
    });

    return () => now.current;
}

/** The line of the page this form stands on. */
export function useLine(): Line {
    const own = useNewLine();

    return useContext(LineOfPage) ?? own;
}
