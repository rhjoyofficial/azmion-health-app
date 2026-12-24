// Where KitRoot has the toast region (toast.tsx, with Sonner): loaded, not carried. A work area loads it when
// its first page shows. The website has no session and so no flash; there it comes with the first thing the
// server says. What the server says before the region is there waits here, and the region says it.
import { router } from '@inertiajs/react';
import {
    Suspense,
    lazy,
    useCallback,
    useEffect,
    useRef,
    useState,
} from 'react';
import { flashWords, limitWords } from '@/hooks/server-words';
import type { ServerWords } from '@/hooks/server-words';

export type ToastRegionProps = {
    /** The words that waited, handed over once; from then on the region listens itself. */
    takeOver: () => readonly ServerWords[];
    last: ServerWords | null;
};

/** The region could not load (no connection): the words themselves, without the look of a toast. */
function PlainWords({ last }: ToastRegionProps) {
    return last ? (
        <p
            role="alert"
            className="fixed inset-x-4 bottom-4 z-50 mx-auto max-w-sm rounded-md bg-surface-inverse px-4 py-3 text-body text-text-on-inverse shadow-raised"
        >
            {last.message}
        </p>
    ) : null;
}

const LoadedRegion = lazy(() =>
    import('./toast').then(
        ({ WaitingToaster }) => ({ default: WaitingToaster }),
        () => ({ default: PlainWords }),
    ),
);

export function ToastRegion({ atOnce }: { atOnce: boolean }) {
    /** null: the region is there. */
    const waiting = useRef<ServerWords[] | null>([]);
    const [last, setLast] = useState<ServerWords | null>(null);
    const takeOver = useCallback(() => {
        const words = waiting.current ?? [];
        waiting.current = null;

        return words;
    }, []);

    useEffect(() => {
        return router.on('flash', (event) => {
            const words = waiting.current ? flashWords(event) : null;

            if (words) {
                waiting.current?.push(words);
                setLast(words);
            }
        });
    }, []);

    useEffect(
        () =>
            // As useLimitToast: Inertia would open its own dialog with the raw JSON.
            router.on('httpException', (event) => {
                const message = waiting.current
                    ? limitWords(event.detail.response)
                    : null;

                if (message !== null) {
                    event.preventDefault();
                    waiting.current?.push({ tone: 'error', message });
                    setLast({ tone: 'error', message });
                }
            }),
        [],
    );

    return atOnce || last ? (
        <Suspense fallback={null}>
            <LoadedRegion takeOver={takeOver} last={last} />
        </Suspense>
    ) : null;
}
