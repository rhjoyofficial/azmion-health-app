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
 * said "Saved" about nothing. One way is left: the write was sent on to a page, and that page failed. Nobody knows then whether it
 * was saved, so that error page is held back too.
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
        const writing = new Set<string>();
        const off = [
            router.on('start', ({ detail: { visit } }) => {
                if (visit.method !== 'get') {
                    writing.add(visit.id);
                    // It is about the write before this one.
                    toast.dismiss(TOAST);
                }
            }),
            router.on('finish', ({ detail: { visit } }) => {
                writing.delete(visit.id);
            }),
            router.on('httpException', (event) => {
                const { response } = event.detail;
                const isWrite = writing.size > 0;

                // useLimitToast has the words of the server for it.
                if (limitWords(response) !== null) {
                    return;
                }

                // The error page of an address that was opened.
                if (isPage(response) && !(isWrite && response.status >= 500)) {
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
