// Where KitRoot has the toast region (toast.tsx, with Sonner): loaded, not carried. A work area loads it when
// its first page shows. The website has no session and so no flash; there it comes with the first thing the
// server says. No word may get lost on the way: what the server says before the region is there waits here, what a
// page says itself waits in toast.tsx, and while the region cannot load the words stand here without its look.
import { router } from '@inertiajs/react';
import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react';
import type { ComponentType } from 'react';
import { EARLY_TOAST, flashWords, limitWords } from '@/hooks/server-words';
import type { ServerWords } from '@/hooks/server-words';

export type ToastRegionProps = {
    /** The words that waited, handed over once; from then on the region listens itself. */
    takeOver: () => readonly ServerWords[];
};

const TRY_AGAIN_MS = 5_000;

export function ToastRegion({ atOnce }: { atOnce: boolean }) {
    /** Read by the listeners; null: the region is there. */
    const waiting = useRef<readonly ServerWords[] | null>([]);
    const [words, setWords] = useState<readonly ServerWords[]>([]);
    const [region, setRegion] = useState<{
        Loaded: ComponentType<ToastRegionProps>;
    } | null>(null);
    const [failures, setFailures] = useState(0);
    const [asked, setAsked] = useState(false);
    const wanted = atOnce || asked || words.length > 0;

    const takeOver = useCallback(() => {
        const left = waiting.current ?? [];
        waiting.current = null;

        return left;
    }, []);

    // A layout effect: Inertia says the flash of the first page right after the first render, and an effect may come
    // after that.
    useLayoutEffect(() => {
        const wait = (said: ServerWords) => {
            waiting.current = [...(waiting.current ?? []), said];
            setWords(waiting.current);
        };
        const offs = [
            router.on('flash', (event) => {
                const said = waiting.current ? flashWords(event) : null;

                if (said) {
                    wait(said);
                }
            }),
            // As useLimitToast: Inertia would open its own dialog with the raw JSON.
            router.on('httpException', (event) => {
                const message = waiting.current
                    ? limitWords(event.detail.response)
                    : null;

                if (message !== null) {
                    event.preventDefault();
                    wait({ tone: 'error', message });
                }
            }),
        ];
        const ask = () => setAsked(true);
        window.addEventListener(EARLY_TOAST, ask);
        offs.push(() => window.removeEventListener(EARLY_TOAST, ask));

        return () => offs.forEach((off) => off());
    }, []);

    useEffect(() => {
        if (!wanted || region) {
            return;
        }

        let gone = false;
        const timer = setTimeout(
            () => {
                import('./toast').then(
                    ({ WaitingToaster }) => {
                        if (!gone) {
                            setRegion({ Loaded: WaitingToaster });
                        }
                    },
                    () => {
                        if (!gone) {
                            setFailures((before) => before + 1);
                        }
                    },
                );
            },
            failures === 0 ? 0 : TRY_AGAIN_MS,
        );

        return () => {
            gone = true;
            clearTimeout(timer);
        };
    }, [wanted, region, failures]);

    if (region) {
        return <region.Loaded takeOver={takeOver} />;
    }

    return failures > 0 && words.length > 0 ? (
        <div
            role="alert"
            className="fixed inset-x-4 bottom-4 z-50 mx-auto flex max-w-sm flex-col gap-2 rounded-md bg-surface-inverse px-4 py-3 text-body text-text-on-inverse shadow-raised"
        >
            {words.map(({ message }, index) => (
                <p key={index}>{message}</p>
            ))}
        </div>
    ) : null;
}
