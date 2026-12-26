// What is known about a write that got no answer. A write ends in one of three ways: it was saved, it was
// not saved (a refusal, a used-up limit, a page that was open too long: each says so itself), or NOBODY
// KNOWS: the line broke, the server had a fault, or the person went on before the answer came. An answer
// can be lost AFTER the server did the work, so the third case never says "not saved".
//
// The work area frame listens once for the whole page (`useFailedWrites`), so a page does nothing
// for it. A visit that handles its own failure returns false in `onNetworkError` or
// `onHttpException`, and Inertia then fires no event. `FailedNote` (failed.tsx) shows the words.
//
// What it takes is told here only; every other failed answer is a message (hooks/server-words.ts, tellOnThePage).
import { router } from '@inertiajs/react';
import { useEffect, useId, useSyncExternalStore } from 'react';
import { tellOnThePage } from '@/hooks/server-words';
import { isExpired } from '@/kit/data/stale-write';
import { isBehindWrite, isHeard, whoAsked } from '@/lib/who-asked';
import type { Asked } from '@/lib/who-asked';

export type Failure = {
    /** `left`: another page was opened, or another button pressed, before the answer came. */
    why: 'offline' | 'server' | 'left';
    /** `page`, `part`: a page, or a part of it, that did not come: nothing was sent, so nothing is unknown. */
    of: 'write' | 'page' | 'part';
    /** The place to look first: the page the write was sent from, or where its result stands. */
    look: string;
    /** When it happened, on the clock of this file. */
    at: number;
};

/** Where the words can stand. An open window covers the page, a page knows more than its frame. */
export type NotePlace = 'frame' | 'page' | 'window';

const RANK: Record<NotePlace, number> = { frame: 0, page: 1, window: 2 };

type Note = {
    id: string;
    place: NotePlace;
    /** Where the results of this page stand, when the page itself is only the form. */
    results?: string;
    since: number;
};
type State = { failure: Failure | null; notes: Note[] };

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

let clock = 0;
const tick = () => (clock += 1);
const now = () => state;
const here = () => window.location.pathname + window.location.search;
const unknown = () => (state.failure?.of === 'write' ? state.failure : null);

type Request = {
    of: Failure['of'];
    /** Method and address: the same ones again are the same write. */
    name: string;
    /** The address of the page it was sent from. */
    from: string;
    look: string;
    /** What was not known when this write went out: it comes back when this one tells nothing new. */
    before: Failure | null;
};

/** Every request that waits for its answer, by the id of its visit. */
const waiting = new Map<string, Request>();
/** The faults whose visit is not known yet: Inertia names it in the `finish` that follows. */
const faults: { why: Failure['why']; who: Asked | undefined }[] = [];
let frames = 0;

/**
 * A fault of the server, a write whose page was refused after it went through, or the first try of the same write still at work
 * (Idempotency, 409).
 */
function isUnanswered(response: {
    status: number;
    data: unknown;
    headers: Record<string, unknown>;
}) {
    const { status, data } = response;
    const { code } = (
        typeof data === 'object' && data !== null ? data : {}
    ) as { code?: unknown };

    return (
        status >= 500 ||
        isBehindWrite(response) ||
        code === 'idempotency_request_in_progress'
    );
}

/** The fault of this visit: one of a write never goes to a list that was fetched beside it, nor the other way round. */
function takeFault(isWrite: boolean): Failure['why'] | undefined {
    const at = faults.findIndex(
        ({ who }) => who === undefined || (who === 'write') === isWrite,
    );

    return at < 0 ? undefined : faults.splice(at, 1)[0]?.why;
}

function listen() {
    let next = { isRead: false, name: '' };
    /** The request that starts now has cut off a write: its page must still tell what was left behind. */
    let isCutting = false;

    const answered = (visitId: string | undefined) => {
        const request = waiting.get(visitId ?? '');
        waiting.delete(visitId ?? '');

        // A full page shows what is saved now, and a part that came is no longer missing.
        if (
            request?.of === 'page' ||
            (request?.of === 'part' && state.failure?.of === 'part')
        ) {
            change({ failure: null });
        }

        return request;
    };

    const offs = [
        tellOnThePage(
            (response) => response === null || isUnanswered(response),
        ),
        router.on('before', ({ detail: { visit } }) => {
            const isRead = visit.method === 'get';
            next = { isRead, name: `${visit.method} ${String(visit.url)}` };

            // A stale save: Inertia opens the page anew with the options of the write, its id among
            // them (Response.handleNonInertiaResponse). The write has its answer.
            if (isRead) {
                waiting.delete(visit.id);
            }
        }),
        router.on('start', ({ detail: { visit } }) => {
            const isPart = visit.only.length > 0 || visit.except.length > 0;
            const of =
                visit.method !== 'get' ? 'write' : isPart ? 'part' : 'page';
            // A list filter cuts off a write as well, but it is no page the person went on to.
            const isKept = isCutting && of !== 'part';
            isCutting = false;

            // The page a person went on to is not the look yet: nothing it brings takes the words away.
            if (of !== 'page' || !isKept) {
                waiting.set(visit.id, {
                    of,
                    name: next.name,
                    from: here(),
                    look:
                        state.notes.find(({ results }) => results)?.results ??
                        here(),
                    before: of === 'write' && !isKept ? unknown() : null,
                });
            }

            if (of === 'write' && !isKept) {
                change({ failure: null });
            }
        }),
        router.on('networkError', (event) => {
            event.preventDefault();
            faults.push({
                why: 'offline',
                who: whoAsked(event.detail.error),
            });
        }),
        router.on('httpException', (event) => {
            const { response } = event.detail;

            if (isUnanswered(response)) {
                // Without this the whole page gives way to an error page, with all that was typed. For a developer too: the
                // cause stands in the log.
                event.preventDefault();
                faults.push({ why: 'server', who: whoAsked(response) });
            }
        }),
        // Before the page's own onSuccess and onError: these may open another page.
        router.on('success', ({ detail: { visitId } }) => {
            answered(visitId);
        }),
        router.on('error', ({ detail: { visitId, errors } }) => {
            const request = answered(visitId);

            // Not done, because the page was too old: an earlier try is as unknown as it was.
            if (request?.before && isExpired(errors)) {
                change({ failure: request.before });
            }
        }),
        router.on('finish', ({ detail: { visit } }) => {
            const request = waiting.get(visit.id);
            waiting.delete(visit.id);
            const isCut =
                (visit.interrupted || visit.cancelled) && !isHeard(visit);
            const why = isCut ? undefined : takeFault(visit.method !== 'get');

            if (request === undefined) {
                return;
            }

            const { of, look, before } = request;

            if (why !== undefined) {
                // The look failed too, or only a part beside it: what is not known stays, for the look as a
                // new object, so that it comes into view.
                const old = of === 'write' ? null : unknown();
                change({
                    failure:
                        old === null
                            ? { why, of, look, at: tick() }
                            : of === 'page'
                              ? { ...old }
                              : old,
                });
            } else if (of !== 'write') {
                return;
            } else if (isCut && visit.interrupted) {
                // The same write once more takes the words over as its `before`; anything else keeps them.
                isCutting = next.isRead || next.name !== request.name;
                change({ failure: { why: 'left', of, look, at: tick() } });
            } else if (isCut && here() !== request.from) {
                // The Back button of the browser: the address is already another one.
                change({ failure: { why: 'left', of, look, at: tick() } });
            } else if (before !== null) {
                // Turned away at the door, by a used-up limit for example.
                change({ failure: before });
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
                    faults.length = 0;
                    change({ failure: null });
                }
            });
        };
    }, []);
}

/** The topmost note; a window that was opened after the failure is about something else. */
const topOf = ({ failure, notes }: State) =>
    notes.reduce<Note | null>(
        (top, note) =>
            (note.place !== 'window' || note.since < (failure?.at ?? 0)) &&
            (top === null || RANK[note.place] >= RANK[top.place])
                ? note
                : top,
        null,
    );

/** The failure, for the one place that shows it now: never two places at the same time. */
export function useFailure(place: NotePlace, results?: string): Failure | null {
    const id = useId();
    const { failure, notes } = useSyncExternalStore(subscribe, now, now);

    useEffect(() => {
        const note = { id, place, results, since: tick() };
        change({ notes: [...state.notes, note] });

        return () =>
            change({ notes: state.notes.filter((one) => one.id !== id) });
    }, [id, place, results]);

    return topOf({ failure, notes })?.id === id ? failure : null;
}
