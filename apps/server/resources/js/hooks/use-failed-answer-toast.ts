import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent } from 'react';
import { limitWords } from '@/hooks/use-limit-toast';
import { toast } from '@/kit/feedback/toast';
import { useI18n } from '@/kit/i18n/i18n';

/** Longer than another toast: three sentences, and it says what to do next. */
const READING_TIME = 15_000;

const TOAST = 'failed-answer';

/**
 * Says every failed answer that nobody else says, on every page: Inertia would show a white box with the English words of the
 * server. A page that speaks for itself returns false from its own `onHttpException` and never comes here.
 *
 * The server never answers a failed write with a page (App\Http\Errors\ErrorPages): for Inertia every page is a success, so the page
 * said "Saved" about nothing. One way is left: the write was sent on to a page (after a save, a refusal, a stale save), and that page
 * failed. Nobody knows then whether it was saved, so that error page is held back too. After a stale save nothing was saved for
 * certain, so there also the page that is gone or not allowed any more.
 */
export function useFailedAnswerToast(): void {
    const { t } = useI18n();
    const say = useEffectEvent((what: 'not_opened' | 'refused' | 'unknown') =>
        toast.error(t(`feedback.failed_answer.${what}`), {
            id: TOAST,
            duration: READING_TIME,
        }),
    );

    useEffect(() => {
        /** The writes on their way, by the id of the visit, and how many requests each of them has. */
        const writing = new Map<string, number>();
        /** Those of them that were refused as stale. */
        const stale = new Set<string>();
        const count = (id: string, by: 1 | -1) => {
            const left = (writing.get(id) ?? 0) + by;

            if (left > 0) {
                writing.set(id, left);
            } else {
                writing.delete(id);
                stale.delete(id);
            }
        };
        const off = [
            // A stale save: Inertia opens the page anew under the id of the write and with its onSuccess, before the write ends.
            router.on('before', ({ detail: { visit } }) => {
                if (visit.method === 'get' && writing.has(visit.id)) {
                    count(visit.id, 1);
                    stale.add(visit.id);
                }
            }),
            router.on('start', ({ detail: { visit } }) => {
                if (visit.method !== 'get') {
                    count(visit.id, 1);
                    // It is about the write before this one.
                    toast.dismiss(TOAST);
                }
            }),
            router.on('finish', ({ detail: { visit } }) => {
                count(visit.id, -1);
            }),
            router.on('httpException', (event) => {
                const { response } = event.detail;
                const isWrite = writing.size > 0;

                // useLimitToast has the words of the server for it.
                if (limitWords(response) !== null) {
                    return;
                }

                // The error page of an address that was opened, also by a write that went through (it is gone now, for example).
                if (
                    isPage(response) &&
                    stale.size === 0 &&
                    !(isWrite && response.status >= 500)
                ) {
                    return;
                }

                event.preventDefault();

                if (!isWrite) {
                    say('not_opened');
                } else if (response.status === 403 || response.status === 404) {
                    say('refused');
                } else {
                    say('unknown');
                }
            }),
        ];

        return () => off.forEach((stop) => stop());
    }, []);
}

const isPage = ({ headers }: { headers: Record<string, unknown> }) =>
    Object.keys(headers).some((name) => name.toLowerCase() === 'x-inertia');
