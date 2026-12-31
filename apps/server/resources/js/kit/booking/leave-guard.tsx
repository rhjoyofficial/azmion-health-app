// Words that are typed and not saved, and a recording that is not sent, live in this page only. So the page asks before it is left:
// for a menu link and a button, for "Back" and "Forward" of the browser, and (the browser's own question) for closing the window.
// "Stay" is the default. It asks as well when the answer to a write would put another page in place of this one (use-send.ts).
//
// Never held up: the emergency page and 999, signing out, and the end of a session.
import { router } from '@inertiajs/react';
import type { PendingVisit } from '@inertiajs/core';
import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { ReactNode } from 'react';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { holdBackButton } from '@/lib/back-button';
import { holdUnsaved } from '@/lib/page-activity';

export type Unsaved = {
    words: boolean;
    recording: boolean;
    /** Not something to save: a payment that is on its way, and nobody can take it back. */
    payment: boolean;
    /** A press that waits for its turn, or whose answer has not come. It ends by itself. */
    press: boolean;
};

/** The words of the question. They come from the page: the guard stands on pages with different ones. */
export type LeaveWords = {
    title: string;
    stay: string;
    go: string;
    /** What is lost. */
    lost: (unsaved: Unsaved) => string;
};

const NOTHING: Unsaved = {
    words: false,
    recording: false,
    payment: false,
    press: false,
};

const isAny = (unsaved: Unsaved) => Object.values(unsaved).some(Boolean);

const Guard = createContext<{
    unsaved: Unsaved;
    /** `isDone`: it is not only over but went through, so it stands in nobody's way any more. */
    note: (what: keyof Unsaved, is: boolean, isDone?: boolean) => void;
    /** Leaves without the question: the person has just answered it in other words. */
    leaveNow: (go: () => void) => void;
    /** What is unsaved at this moment, also inside a callback that was made earlier. */
    unsavedNow: () => Unsaved;
    /** Asks before it goes. */
    askToLeave: (go: () => void) => void;
}>({
    unsaved: NOTHING,
    note: () => {},
    leaveNow: (go) => go(),
    unsavedNow: () => NOTHING,
    askToLeave: (go) => go(),
});

export const useLeaveGuard = () => useContext(Guard);

const isEmergencyPage = (path: string) => path.endsWith('/emergency');

/**
 * A visit that takes this page away. Not the same address (the window "sign in again" asks for it when the session is over), not a
 * write: the page sends its own on purpose, and signing out is one too.
 */
const leaves = ({ method, url, async, prefetch }: PendingVisit) =>
    method === 'get' &&
    !async &&
    !prefetch &&
    url.pathname !== window.location.pathname &&
    !isEmergencyPage(url.pathname);

/** Where this page stands among the pages of the browser, when the browser can say it (Safari before 26.2 cannot). */
const placeInHistory = () =>
    (window as { navigation?: { currentEntry?: { index: number } } }).navigation
        ?.currentEntry?.index ?? null;

/**
 * Tells the page that something of it is nowhere else. Works for the closing of the window also without a LeaveGuard around it.
 * `isDone` is asked at its end, and is the same function every time: when it is true, whoever was asked meanwhile goes on.
 */
export function useUnsaved(
    what: keyof Unsaved,
    is: boolean,
    isDone?: () => boolean,
): void {
    const { note } = useLeaveGuard();

    useEffect(() => {
        if (!is) {
            return;
        }

        // A press on a telephone number: Chrome asks "leave the page?" before it opens the telephone. Nobody waits for that at 999.
        let isCalling = false;
        const onPress = (event: MouseEvent) => {
            if (
                event.target instanceof Element &&
                event.target.closest('a[href^="tel:"]')
            ) {
                isCalling = true;
                window.setTimeout(() => (isCalling = false), 1_000);
            }
        };
        const ask = (event: BeforeUnloadEvent) => {
            if (isCalling) {
                isCalling = false;
            } else {
                event.preventDefault();
            }
        };

        // A press or a payment on its way is nothing to come back to.
        const letGo =
            what === 'words' || what === 'recording' ? holdUnsaved() : null;

        note(what, true);
        window.addEventListener('click', onPress, { capture: true });
        window.addEventListener('beforeunload', ask);

        return () => {
            note(what, false, isDone?.());
            letGo?.();
            window.removeEventListener('click', onPress, { capture: true });
            window.removeEventListener('beforeunload', ask);
        };
    }, [what, is, isDone, note]);
}

export function LeaveGuard({
    words,
    children,
}: {
    words: LeaveWords;
    children: ReactNode;
}) {
    const [unsaved, setUnsaved] = useState<Unsaved>(NOTHING);
    /** Where the person wants to go; null = nobody asked. */
    const [wish, showWish] = useState<{ go: () => void } | null>(null);
    const wished = useRef(wish);
    const setWish = useCallback((next: { go: () => void } | null) => {
        wished.current = next;
        showWish(next);
    }, []);
    const isFree = useRef(false);
    const latest = useRef(unsaved);
    /** How many parts of the page say so: the notes and the prescription of one consult are both words. */
    const parts = useRef<Record<keyof Unsaved, number>>({
        words: 0,
        recording: 0,
        payment: 0,
        press: 0,
    });
    const isUnsaved = isAny(unsaved);

    // The same functions for as long as the page lives: useUnsaved() would start again with every new one.
    const note = useCallback(
        (what: keyof Unsaved, is: boolean, isDone = false) => {
            parts.current[what] += is ? 1 : -1;
            latest.current = {
                ...latest.current,
                [what]: parts.current[what] > 0,
            };
            setUnsaved(latest.current);
            const { current: open } = wished;

            if (isDone && open !== null && !isAny(latest.current)) {
                setWish(null);
                open.go();
            }
        },
        [setWish],
    );
    const unsavedNow = useCallback(() => latest.current, []);
    const leaveNow = useCallback((go: () => void) => {
        isFree.current = true;
        go();
        isFree.current = false;
    }, []);
    const askToLeave = useCallback(
        (go: () => void) => setWish({ go: () => leaveNow(go) }),
        [leaveNow, setWish],
    );
    const guard = useMemo(
        () => ({ unsaved, note, leaveNow, unsavedNow, askToLeave }),
        [unsaved, note, leaveNow, unsavedNow, askToLeave],
    );

    // The page is gone: nobody is led anywhere by what ends after it. (Before the same of the children, so before note().)
    useEffect(
        () => () => {
            wished.current = null;
        },
        [],
    );

    useEffect(() => {
        if (!isUnsaved) {
            return;
        }

        const path = window.location.pathname;
        let place = placeInHistory();
        let mayPass = false;

        const stopListening = router.on('before', ({ detail: { visit } }) => {
            if (isFree.current || !leaves(visit)) {
                return;
            }

            setWish({ go: () => leaveNow(() => router.visit(visit.url)) });

            return false;
        });

        // The browser has gone back already when it says so. The page goes to its own place again and asks there.
        const letGo = holdBackButton((event) => {
            const now = window.location.pathname;

            if (mayPass || isEmergencyPage(now)) {
                mayPass = false;

                return;
            }

            // A jump to a place on this page: Inertia only writes it down.
            if (event.state === null) {
                place = placeInHistory();

                return;
            }

            // Inertia would draw the page from the history now, and a page that is drawn again has lost its words.
            event.stopImmediatePropagation();

            if (now === path) {
                place = placeInHistory();

                return;
            }

            const index = placeInHistory();
            const steps = index === null || place === null ? -1 : index - place;

            window.history.go(-steps);
            setWish({
                go: () => {
                    mayPass = true;
                    window.history.go(steps);
                },
            });
        });

        return () => {
            stopListening();
            letGo();
            setWish(null);
        };
    }, [isUnsaved, leaveNow, setWish]);

    return (
        <Guard value={guard}>
            {children}
            <ConfirmDialog
                tone="danger"
                open={wish !== null && isUnsaved}
                onOpenChange={() => setWish(null)}
                title={words.title}
                description={words.lost(unsaved)}
                cancelLabel={words.stay}
                confirmLabel={words.go}
                onConfirm={() => {
                    setWish(null);
                    wish?.go();
                }}
            />
        </Guard>
    );
}
