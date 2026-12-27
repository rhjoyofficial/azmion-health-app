// The presses of a page with several forms go to the server one after the other (plan-WP-23, 23a). Beside each other they do harm: the
// browser ends the first when the second leaves, and what is saved makes the version of the second one old, so somebody would read
// "Someone else changed this" about a press of their own.
//
// The page asks before it is left while a press waits or is on its way, and while words are typed that nobody saved. A visit of Inertia ends the write that is under way, so when
// the page is left all the same, the next one says what became of the presses.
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
import { LeaveGuard, useUnsaved } from '@/kit/booking/leave-guard';
import { toast } from '@/kit/feedback/toast';
import { useI18n } from '@/kit/i18n/i18n';

/**
 * Why nobody will hear of a press what it wanted to hear: the one before it did not go through, the server did not answer or work, the
 * page was left while it waited, or while it was on its way.
 */
export type NotSent = 'before' | 'lost' | 'server' | 'gone' | 'left';

/** How a turn ends. `cut`: another visit ended the request, and nobody knows whether the server had it. */
export type End = {
    (isDone: boolean): void;
    cut: () => void;
};

export type Turn = {
    /** Says `end` once: did it go through? After a `cut` it can still say it: the answer led to another page of its own. */
    start: (end: End) => void;
    /** It will not be sent. */
    drop: (why: NotSent) => void;
    /** It may be sent though nobody knows what became of an earlier write: the server knows this one by its key. */
    isKnown?: () => boolean;
    /** Somebody pressed a button for it, and wants to know. */
    isPress?: boolean;
};

export class Line {
    private waiting: Turn[] = [];
    private running: Turn | null = null;
    private isRunning = false;
    private wantsPage = false;
    /** The address of the page, while nobody knows what became of a write. */
    private unsureAt: string | null = null;
    /** Another page has been asked for: nothing is sent until it is there or has failed. This stops listening for that. */
    private stopHolding: (() => void) | null = null;
    /** That other page ended the request of the running turn. */
    private isCut = false;
    /** The running turn is not sent yet: the page asks first how things stand. */
    private isLooking = false;
    /** The page is being loaded again. */
    private isLoading = false;
    private isWentThrough = true;

    /**
     * `draw`: the page is drawn, and then next() is called. So every turn is built from what the write before it brought.
     * `tell`: is there a press that waits or is on its way?
     */
    constructor(
        private readonly draw: () => void,
        private readonly tell: (isOpen: boolean) => void = () => {},
    ) {}

    get isBusy(): boolean {
        return this.isRunning;
    }

    /** What the next page has to say of the presses that are not through: one was never sent, or one was on its way. */
    get open(): 'gone' | 'left' | null {
        if (this.waiting.some((turn) => turn.isPress)) {
            return 'gone';
        }

        return this.running?.isPress
            ? this.isLooking
                ? 'gone'
                : 'left'
            : null;
    }

    /** Every press since the line was last without one went through. */
    readonly isAllDone = (): boolean => this.isWentThrough;

    add(turn: Turn): void {
        if (turn.isPress && this.open === null) {
            this.isWentThrough = true;
        }

        if (this.isRunning) {
            this.waiting.push(turn);
        } else {
            this.isRunning = true;
            this.start(turn);
        }
        this.note();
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

    /** Hears of a visit that asks for another page. */
    watch(): () => void {
        return router.on('start', ({ detail: { visit } }) => {
            if (visit.method === 'get' && !visit.async && !visit.prefetch) {
                this.hold();
            }
        });
    }

    next(): void {
        if (this.stopHolding !== null) {
            return;
        }

        if (this.isCut) {
            this.giveUp();
        }

        if (!this.isRunning || this.isLoading || this.running !== null) {
            return;
        }

        if (this.wantsPage) {
            this.wantsPage = false;
            this.isLoading = true;
            router.reload({
                onSuccess: () => this.beSure(),
                onNetworkError: () => false,
                onFinish: () => {
                    this.isLoading = false;
                    this.draw();
                },
            });

            return;
        }
        const turn = this.waiting.shift();

        if (turn === undefined) {
            this.isRunning = false;
        } else {
            this.start(turn);
        }
        this.note();
    }

    /** The page is left. One press speaks for all of them. */
    leave(): void {
        const first = this.waiting.find((turn) => turn.isPress);

        if (first !== undefined) {
            first.drop('gone');
        } else if (this.running !== null && (this.isCut || this.isLooking)) {
            // One that is neither goes on, and says itself what became of it.
            this.running.drop(this.isCut ? 'left' : 'gone');
        }
        this.letGo();
        this.isCut = false;
        this.waiting = [];
        this.running = null;
        this.isRunning = false;
    }

    /**
     * Until the visit is over that began, or that ended the running write. Then the page is drawn: when another one has come, this one
     * is not drawn any more, and leave() is called.
     */
    private hold(): void {
        this.stopHolding ??= router.on('finish', ({ detail: { visit } }) => {
            if (!visit.async && !visit.prefetch) {
                this.letGo();
                this.draw();
            }
        });
    }

    private letGo(): void {
        this.stopHolding?.();
        this.stopHolding = null;
    }

    /** The page that ended the running write did not come. */
    private giveUp(): void {
        const { running } = this;
        this.isCut = false;
        this.running = null;
        this.isWentThrough = false;
        running?.drop('lost');
        this.dropAll('before');
        this.note();
    }

    private note(): void {
        this.tell(this.open !== null);
    }

    private start(turn: Turn): void {
        this.running = turn;

        if (this.unsureAt !== null && turn.isKnown?.() !== true) {
            void this.lookFirst(this.unsureAt, turn);
        } else {
            this.go(turn);
        }
    }

    private go(turn: Turn): void {
        const end = (isDone: boolean) => {
            if (this.running !== turn) {
                return;
            }
            this.running = null;
            this.isCut = false;

            if (!isDone) {
                this.isWentThrough = false;
                this.dropAll('before');
            }

            if (this.wantsPage || this.waiting.length > 0) {
                this.draw();
            } else {
                this.isRunning = false;
            }
            this.note();
        };
        // Whoever waits is dropped only when it is known whether this page is left: they say it on the page that is there then.
        const cut = () => {
            if (this.running === turn) {
                this.isCut = true;
                this.hold();
            }
        };

        turn.start(Object.assign(end, { cut }));
    }

    /**
     * Asks whether the server works before the page is loaded: the error page would take the place of this one, with everything that
     * was typed.
     */
    private async lookFirst(url: string, turn: Turn): Promise<void> {
        this.isLooking = true;
        const { status } = await requestJson(url, { method: 'GET' });
        this.isLooking = false;

        // The page was left meanwhile.
        if (this.running !== turn) {
            return;
        }

        // Another page is on its way: it waits like the others.
        if (this.stopHolding !== null) {
            this.running = null;
            this.waiting.unshift(turn);

            return;
        }

        // Nobody is signed in any more: the write says so itself.
        if (status === 401 || status === 419) {
            this.go(turn);

            return;
        }
        this.running = null;

        if (status === 0 || status === 429 || status >= 500) {
            this.isWentThrough = false;
            turn.drop(status === 0 ? 'lost' : 'server');
            this.dropAll('before');
            this.note();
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

function useNewLine(tell?: (isOpen: boolean) => void): Line {
    const [round, draw] = useReducer((now: number) => now + 1, 0);
    const [line] = useState(() => new Line(draw, tell));

    useEffect(() => line.watch(), [line]);
    useEffect(() => line.next(), [line, round]);
    useEffect(() => () => line.leave(), [line]);

    return line;
}

/** The words of the next page, for a page that is loaded anew: React does not hear that it goes. */
const MARK = 'dorodi-press';
const MARK_MS = 60_000;

const wordsOf = { gone: 'not_sent_gone', left: 'left_unsure' } as const;

/** For when there is no form any more that could say it. */
export function useSayLeft(): (why: 'gone' | 'left') => void {
    const { t } = useI18n();

    return (why) => {
        toast.error(t(`videos_common.form.${wordsOf[why]}`));
    };
}

function useMark(line: Line): void {
    const say = useNow(useSayLeft());

    useEffect(() => {
        try {
            const [why, at] = (window.sessionStorage.getItem(MARK) ?? '').split(
                ' ',
            );
            window.sessionStorage.removeItem(MARK);

            if (
                (why === 'gone' || why === 'left') &&
                Date.now() - Number(at) < MARK_MS
            ) {
                say()(why);
            }
        } catch {
            // A browser that keeps nothing: the question before was all there is.
        }

        const onHide = ({ persisted }: PageTransitionEvent) => {
            const why = line.open;

            // `persisted`: the page can come back as it is, and says it itself.
            if (why === null || persisted) {
                return;
            }

            try {
                window.sessionStorage.setItem(MARK, `${why} ${Date.now()}`);
            } catch {
                // As above.
            }
        };
        window.addEventListener('pagehide', onHide);

        return () => window.removeEventListener('pagehide', onHide);
        // oxlint-disable-next-line react-hooks/exhaustive-deps
    }, [line]);
}

/** Below the guard, which it speaks to. */
function Open({
    line,
    isPressed,
    hasTyping,
}: {
    line: Line;
    isPressed: boolean;
    hasTyping: boolean;
}) {
    useUnsaved('press', isPressed, line.isAllDone);
    useUnsaved('words', hasTyping, line.isAllDone);

    return null;
}

export function WriteLine({
    hasTyping = false,
    children,
}: {
    /** Words on the page that nobody has saved: it asks before it is left. */
    hasTyping?: boolean;
    children: ReactNode;
}) {
    const { t } = useI18n();
    const [isPressed, setPressed] = useState(false);
    const line = useNewLine(setPressed);
    useMark(line);

    return (
        <LineOfPage value={line}>
            <LeaveGuard
                words={{
                    title: t('videos_common.leave.title'),
                    stay: t('videos_common.leave.stay'),
                    go: t('videos_common.leave.go'),
                    // Words that are on their way are typed too, and only the press may still save them.
                    lost: ({ press }) =>
                        t(`videos_common.leave.${press ? 'press' : 'words'}`),
                }}
            >
                <Open line={line} isPressed={isPressed} hasTyping={hasTyping} />
                {children}
            </LeaveGuard>
        </LineOfPage>
    );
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
