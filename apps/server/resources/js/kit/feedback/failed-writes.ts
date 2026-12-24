// What is known about a write that got no answer. A write ends in one of three ways: it was saved, it was
// not saved (a refusal, a used-up limit, a page that was open too long: each says so itself), or NOBODY
// KNOWS: the line broke, the server had a fault, or the person went on before the answer came. An answer
// can be lost AFTER the server did the work, so the third case never says "not saved".
//
// The work area frame listens once for the whole page (`useFailedWrites`), so a page does nothing
// for it. A visit that handles its own failure returns false in `onNetworkError` or
// `onHttpException`, and Inertia then fires no event. `FailedNote` (failed.tsx) shows the words.
import { router } from '@inertiajs/react';
import { useEffect, useId, useSyncExternalStore } from 'react';

export type Failure = {
    /** `left`: another page was opened before the answer came. */
    why: 'offline' | 'server' | 'left';
    /** A page that did not open: nothing was sent, so nothing is unknown. */
    isOpening: boolean;
    /** The address the write was sent from: the first place to look. */
    from: string;
};

/** Where the words can stand. An open window covers the page, a page knows more than its frame. */
export type NotePlace = 'frame' | 'page' | 'window';

const RANK: Record<NotePlace, number> = { frame: 0, page: 1, window: 2 };

type State = {
    failure: Failure | null;
    notes: { id: string; place: NotePlace }[];
};

let state: State = { failure: null, notes: [] };
const readers = new Set<() => void>();

function change(next: Partial<State>) {
    state = { ...state, ...next };
    readers.forEach((read) => read());
}

function subscribe(read: () => void) {
    readers.add(read);

    return () => {
        readers.delete(read);
    };
}

const now = () => state;
const here = () => window.location.pathname + window.location.search;

/** The writes that wait for an answer: the visit and the address it was sent from. */
const waiting = new Map<string, string>();
/** The full pages on their way: when one arrives, the old words have done their work. */
const opening = new Set<string>();
let frames = 0;

function fail(why: Failure['why']) {
    const [from] = waiting.values();

    if (from !== undefined) {
        change({ failure: { why, isOpening: false, from } });
    } else if (state.failure !== null && !state.failure.isOpening) {
        // The look failed too: what is not known stays, as a new object, so that it comes into view.
        change({ failure: { ...state.failure } });
    } else {
        change({ failure: { why, isOpening: true, from: here() } });
    }
}

/** A fault of the server, or the first try of the same write still at work (Idempotency, 409). */
function isUnanswered({ status, data }: { status: number; data: unknown }) {
    const { code } = (
        typeof data === 'object' && data !== null ? data : {}
    ) as { code?: unknown };

    return status >= 500 || code === 'idempotency_request_in_progress';
}

function listen() {
    let isNextRead = false;
    let hasLeft = false;

    const offs = [
        router.on('before', ({ detail: { visit } }) => {
            isNextRead = visit.method === 'get';

            // A stale save: Inertia opens the page anew with the options of the write, its id among
            // them (Response.handleNonInertiaResponse). The write has its answer.
            if (isNextRead) {
                waiting.delete(visit.id);
            }
        }),
        router.on('start', ({ detail: { visit } }) => {
            if (visit.method !== 'get') {
                waiting.set(visit.id, here());
                change({ failure: null });
            } else if (hasLeft) {
                // The page that is opened now must still tell what was left behind.
                hasLeft = false;
            } else if (visit.only.length === 0 && visit.except.length === 0) {
                opening.add(visit.id);
            }
        }),
        router.on('networkError', (event) => {
            event.preventDefault();
            fail('offline');
        }),
        router.on('httpException', (event) => {
            if (isUnanswered(event.detail.response)) {
                // Without this the whole page gives way to an error page, with all that was typed.
                event.preventDefault();
                fail('server');
            }
        }),
        // Before the page's own onSuccess and onError: these may open another page.
        router.on('success', ({ detail: { visitId = '' } }) => {
            waiting.delete(visitId);

            if (opening.delete(visitId)) {
                change({ failure: null });
            }
        }),
        router.on('error', ({ detail: { visitId = '' } }) => {
            waiting.delete(visitId);
        }),
        router.on('finish', ({ detail: { visit } }) => {
            opening.delete(visit.id);
            const from = waiting.get(visit.id);
            waiting.delete(visit.id);

            if (from === undefined) {
                return;
            }

            // A second write that takes the place of the first answers with the page as it is then.
            const isLeft = visit.interrupted && isNextRead;
            // The Back button of the browser: the address is already another one.
            const isBack = visit.cancelled && here() !== from;

            if (isLeft || isBack) {
                hasLeft = isLeft;
                change({ failure: { why: 'left', isOpening: false, from } });
            }
        }),
    ];

    return () => offs.forEach((off) => off());
}

/** Called once by the frame of every signed-in page. */
export function useFailedWrites(): void {
    useEffect(() => {
        frames += 1;
        const stop = listen();

        return () => {
            stop();
            frames -= 1;
            // The next page brings its own frame in the same moment. None: the person signed out, and
            // the words are not for whoever signs in next.
            queueMicrotask(() => {
                if (frames === 0) {
                    waiting.clear();
                    opening.clear();
                    change({ failure: null });
                }
            });
        };
    }, []);
}

const topOf = ({ notes }: State) =>
    notes.reduce<State['notes'][number] | null>(
        (top, note) =>
            top === null || RANK[note.place] >= RANK[top.place] ? note : top,
        null,
    );

/** The failure, for the one place that shows it now: never two places at the same time. */
export function useFailure(place: NotePlace): Failure | null {
    const id = useId();
    const { failure, notes } = useSyncExternalStore(subscribe, now, now);

    useEffect(() => {
        change({ notes: [...state.notes, { id, place }] });

        return () =>
            change({ notes: state.notes.filter((note) => note.id !== id) });
    }, [id, place]);

    return topOf({ failure, notes })?.id === id ? failure : null;
}
