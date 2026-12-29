// Whose failure is this? The events of Inertia for a failed answer and for a dead line do not say which visit they are about, and a
// failure means something else for each: a write may have been saved all the same, a list in the background has nothing to do with it.
//
// So every visit marks its own answers here, before the page and the listeners of the app hear of them. Called once, by
// kit/theme/kit-root.tsx.
import { router } from '@inertiajs/react';

/**
 * `write`: the write itself, and the page behind it, which the browser opens by itself (isBehindWrite tells the two apart).
 * `stale`: the write was refused as stale, and this is the page that was opened anew: nothing was saved, for certain.
 * `page`: a page or a part of one that was only asked for.
 */
export type Asked = 'write' | 'stale' | 'page';

/** What the server says about every failure: the method of the request that failed (App\Http\Middleware\SayWhatFailed). */
const FAILED_METHOD = 'x-dorodi-failed';

type Answers = {
    onHttpException?: (response: object) => unknown;
    onNetworkError?: (error: object) => unknown;
};

const asked = new WeakMap<object, Asked>();

/** The first one counts: the page after a stale save has the callbacks of the write as well, and they mark it a second time. */
function mark(answer: object, who: Asked): void {
    if (!asked.has(answer)) {
        asked.set(answer, who);
    }
}

/** The visits whose own page has been asked what it says about their failure. */
const heard = new WeakSet<object>();

/**
 * The page of this visit knows how it failed. It may send the next write from there, and then Inertia calls the first one interrupted
 * although its answer is there.
 */
export const isHeard = (visit: object): boolean => heard.has(visit);

/** For a page that says itself that this visit was cut off: Inertia asks nobody then. */
export const noteHeard = (visit: object): void => {
    heard.add(visit);
};

/** Undefined for something that no visit has marked. */
export const whoAsked = (answer: object): Asked | undefined =>
    asked.get(answer);

/**
 * The write reached the server and was sent on, and the page behind it is what failed or was refused. Nobody knows then whether
 * the write was saved, whatever the status says: "too many tries" is about the page.
 */
export function isBehindWrite(answer: {
    headers?: Record<string, unknown>;
}): boolean {
    return (
        asked.get(answer) === 'write' &&
        answer.headers?.[FAILED_METHOD] === 'GET'
    );
}

export function noteWhoAsked(): void {
    /** The writes on their way, by the id of the visit. */
    const writing = new Map<string, 'write' | 'stale'>();

    // A stale save: Inertia opens the page anew under the id of the write and with its options, before the write ends.
    router.on('before', ({ detail: { visit } }) => {
        if (visit.method === 'get' && writing.has(visit.id)) {
            writing.set(visit.id, 'stale');
        }
    });

    router.on('start', ({ detail: { visit } }) => {
        if (visit.method !== 'get') {
            writing.set(visit.id, 'write');
        }

        const who = writing.get(visit.id) ?? 'page';
        // Here the visit is the one that Inertia asks for its callbacks when the answer comes.
        const own = visit as Answers;
        const { onHttpException, onNetworkError } = own;

        own.onHttpException = (response) => {
            mark(response, who);
            heard.add(visit);

            return onHttpException?.(response);
        };
        own.onNetworkError = (error) => {
            mark(error, who);
            heard.add(visit);

            return onNetworkError?.(error);
        };
    });

    router.on('finish', ({ detail: { visit } }) => {
        if (visit.method === 'get' || writing.get(visit.id) !== 'stale') {
            writing.delete(visit.id);
        }
    });
}
