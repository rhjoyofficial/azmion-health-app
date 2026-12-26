import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef } from 'react';
import { limitWords } from '@/hooks/use-limit-toast';
import { toast } from '@/kit/feedback/toast';
import { useI18n } from '@/kit/i18n/i18n';
import { isBehindWrite, whoAsked } from '@/lib/who-asked';

/** Longer than another toast: three sentences, and it says what to do next. */
const READING_TIME = 15_000;

const TOAST = 'failed-answer';

type What = 'not_opened' | 'refused' | 'unknown';

/**
 * Says every failed answer and every dead line that nobody else says, on every page: Inertia would show a white box with the English
 * words of the server, or nothing at all. A page that speaks for itself returns false from its own `onHttpException` or
 * `onNetworkError` and never comes here.
 *
 * The server never answers a failed write with a page (App\Http\Errors\ErrorPages): for Inertia every page is a success, so the page
 * said "Saved" about nothing. One way is left: the write was sent on to a page (after a save, a refusal, a stale save), and that page
 * failed or was refused. That error page is held back too, and unless the save was stale nobody knows whether it was saved.
 */
export function useFailedAnswerToast(): void {
    const { t } = useI18n();
    const isSaid = useRef(false);
    const say = useEffectEvent((what: What) => {
        isSaid.current = true;
        toast.error(t(`feedback.failed_answer.${what}`), {
            id: TOAST,
            duration: READING_TIME,
        });
    });

    useEffect(() => {
        const off = [
            router.on('start', ({ detail: { visit } }) => {
                if (isSaid.current && visit.method !== 'get') {
                    // It is about the write before this one.
                    isSaid.current = false;
                    toast.dismiss(TOAST);
                }
            }),
            router.on('httpException', (event) => {
                const { response } = event.detail;

                // useLimitToast has the words of the server for it.
                if (limitWords(response) !== null) {
                    return;
                }

                const isOnlyAsked = whoAsked(response) === 'page';

                // The error page of an address that was opened.
                if (isOnlyAsked && isPage(response)) {
                    return;
                }

                event.preventDefault();

                if (isOnlyAsked) {
                    say('not_opened');
                } else if (
                    [403, 404].includes(response.status) &&
                    !isBehindWrite(response)
                ) {
                    say('refused');
                } else {
                    say('unknown');
                }
            }),
            router.on('networkError', (event) => {
                event.preventDefault();
                say(
                    whoAsked(event.detail.error) === 'page'
                        ? 'not_opened'
                        : 'unknown',
                );
            }),
        ];

        return () => off.forEach((stop) => stop());
    }, []);
}

const isPage = ({ headers }: { headers: Record<string, unknown> }) =>
    Object.keys(headers).some((name) => name.toLowerCase() === 'x-inertia');
