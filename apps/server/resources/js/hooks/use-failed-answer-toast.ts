import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent } from 'react';
import { deadLine, FAILED_TOAST, failedAnswer } from '@/hooks/server-words';
import type { Failed } from '@/hooks/server-words';
import { toast } from '@/kit/feedback/toast';
import { useI18n } from '@/kit/i18n/i18n';

/**
 * Says every failed answer and every dead line that nobody else says, on every page: Inertia would show a white box with the English
 * words of the server, or nothing at all. A page that speaks for itself returns false from its own `onHttpException` or
 * `onNetworkError` and never comes here. Who says what: hooks/server-words.ts. Until this is loaded the same is said by
 * kit/feedback/toast-region.tsx.
 */
export function useFailedAnswerToast(): void {
    const { t } = useI18n();
    const say = useEffectEvent((event: Event, what: Failed | null) => {
        if (what !== null) {
            event.preventDefault();
            toast.error(t(`feedback.failed_answer.${what}`), FAILED_TOAST);
        }
    });

    useEffect(() => {
        const off = [
            router.on('start', ({ detail: { visit } }) => {
                // It is about the write before this one. Only when it is there: a message that goes makes React draw at once.
                if (visit.method !== 'get' && toast.has(FAILED_TOAST.id)) {
                    toast.dismiss(FAILED_TOAST.id);
                }
            }),
            router.on('httpException', (event) =>
                say(event, failedAnswer(event.detail.response)),
            ),
            router.on('networkError', (event) =>
                say(event, deadLine(event.detail.error)),
            ),
        ];

        return () => off.forEach((stop) => stop());
    }, []);
}
