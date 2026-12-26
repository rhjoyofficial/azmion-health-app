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
import { useI18n } from '@/kit/i18n/i18n';
import { holdBackButton } from '@/lib/back-button';

export type Unsaved = {
    words: boolean;
    recording: boolean;
    /** Not something to save: a payment that is on its way, and nobody can take it back. */
    payment: boolean;
};

const NOTHING: Unsaved = { words: false, recording: false, payment: false };

const Guard = createContext<{
    unsaved: Unsaved;
    note: (what: keyof Unsaved, is: boolean) => void;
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

/** Tells the page that something of it is nowhere else. Works for the closing of the window also without a LeaveGuard around it. */
export function useUnsaved(what: keyof Unsaved, is: boolean): void {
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

        note(what, true);
        window.addEventListener('click', onPress, { capture: true });
        window.addEventListener('beforeunload', ask);

        return () => {
            note(what, false);
            window.removeEventListener('click', onPress, { capture: true });
            window.removeEventListener('beforeunload', ask);
        };
    }, [what, is, note]);
}

export function LeaveGuard({ children }: { children: ReactNode }) {
    const { t } = useI18n();
    const [unsaved, setUnsaved] = useState<Unsaved>(NOTHING);
    /** Where the person wants to go; null = nobody asked. */
    const [wish, setWish] = useState<{ go: () => void } | null>(null);
    const isFree = useRef(false);
    const latest = useRef(unsaved);
    const isUnsaved = unsaved.words || unsaved.recording || unsaved.payment;

    // The same functions for as long as the page lives: useUnsaved() would start again with every new one.
    const note = useCallback((what: keyof Unsaved, is: boolean) => {
        latest.current = { ...latest.current, [what]: is };
        setUnsaved(latest.current);
    }, []);
    const unsavedNow = useCallback(() => latest.current, []);
    const leaveNow = useCallback((go: () => void) => {
        isFree.current = true;
        go();
        isFree.current = false;
    }, []);
    const askToLeave = useCallback(
        (go: () => void) => setWish({ go: () => leaveNow(go) }),
        [leaveNow],
    );
    const guard = useMemo(
        () => ({ unsaved, note, leaveNow, unsavedNow, askToLeave }),
        [unsaved, note, leaveNow, unsavedNow, askToLeave],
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
    }, [isUnsaved, leaveNow]);

    return (
        <Guard value={guard}>
            {children}
            <ConfirmDialog
                tone="danger"
                open={wish !== null && isUnsaved}
                onOpenChange={() => setWish(null)}
                title={t('booking_steps.leave.title')}
                description={[
                    unsaved.payment ? t('booking_steps.leave.payment') : null,
                    unsaved.words && unsaved.recording
                        ? t('booking_steps.leave.both')
                        : unsaved.recording
                          ? t('booking_steps.leave.recording')
                          : unsaved.words
                            ? t('booking_steps.leave.words')
                            : null,
                ]
                    .filter((line) => line !== null)
                    .join(' ')}
                cancelLabel={t('booking_steps.leave.stay')}
                cancelFirst
                confirmLabel={t('booking_steps.leave.go')}
                onConfirm={() => {
                    setWish(null);
                    wish?.go();
                }}
            />
        </Guard>
    );
}
