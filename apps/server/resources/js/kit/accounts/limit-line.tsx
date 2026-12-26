// A used-up limit (HTTP 429) as a line at the form or in the dialog that was sent. The words also
// come as a toast (hooks/use-limit-toast), but a toast is gone in seconds and must never be the
// only place of an error. `sending` = the write of THIS form is on its way: only then the answer
// is about it. A 429 that no form on the page was sending is `useUnclaimedLimit`'s, and the
// AccountPage frame shows it at the top. Not announced: the toast is read out already.
// `takesFocus`: the button that was pressed is shut meanwhile and loses the focus; the reading goes on here (kit/booking/news-focus).
import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useState } from 'react';
import { limitWords } from '@/hooks/use-limit-toast';
import { useFocusOnNews } from '@/kit/booking/news-focus';
import { Alert } from '@/kit/feedback/alert';

/** The answers a line on the page has shown, so that the frame does not show them again. */
const claimed = new WeakSet<object>();

export function LimitLine({
    sending,
    takesFocus = false,
}: {
    sending: boolean;
    takesFocus?: boolean;
}) {
    const [words, setWords] = useState<string | null>(null);
    const box = useFocusOnNews(takesFocus ? words : null);
    const [wasSending, setWasSending] = useState(sending);

    // A new send takes the old words away (adjusting state on a prop change, during render).
    if (sending !== wasSending) {
        setWasSending(sending);

        if (sending) {
            setWords(null);
        }
    }

    const onLimit = useEffectEvent((response: object, said: string) => {
        if (sending) {
            claimed.add(response);
            setWords(said);
        }
    });

    useEffect(
        () =>
            router.on('httpException', ({ detail: { response } }) => {
                const said = limitWords(response);

                if (said !== null) {
                    onLimit(response, said);
                }
            }),
        [],
    );

    return words === null ? null : (
        <div
            ref={box}
            tabIndex={takesFocus ? -1 : undefined}
            className="scroll-mt-24 scroll-mb-6 outline-none"
        >
            <Alert tone="danger" title={words} />
        </div>
    );
}

/**
 * The words of a used-up limit that no form on the page was sending: a write sent again after the
 * second step, a download, a button without a form. They go when the next request starts.
 */
export function useUnclaimedLimit(): string | null {
    const [words, setWords] = useState<string | null>(null);

    useEffect(() => {
        const offs = [
            router.on('start', () => setWords(null)),
            router.on('httpException', ({ detail: { response } }) => {
                const said = limitWords(response);

                if (said !== null) {
                    // After every line on the page has heard the same event.
                    queueMicrotask(() => {
                        if (!claimed.has(response)) {
                            setWords(said);
                        }
                    });
                }
            }),
        ];

        return () => offs.forEach((off) => off());
    }, []);

    return words;
}
