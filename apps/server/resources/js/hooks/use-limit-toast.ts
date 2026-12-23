import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from '@/kit/feedback/toast';

/** The words of a used-up limit: HTTP 429 with problem+json (App\Core\Http\RateLimits); null for any other answer. */
export function limitWords(response: {
    status: number;
    data: unknown;
    headers: Record<string, unknown>;
}): string | null {
    const type = Object.entries(response.headers).find(
        ([name]) => name.toLowerCase() === 'content-type',
    )?.[1];

    if (
        response.status !== 429 ||
        !String(type).includes('application/problem+json')
    ) {
        return null;
    }

    const { title } = (response.data ?? {}) as { title?: unknown };

    return typeof title === 'string' && title !== '' ? title : null;
}

/**
 * A used-up limit answers problem+json also to an Inertia visit, and Inertia would open its own
 * dialog with the raw JSON. Say the title (already in the page language) as an error toast instead;
 * the visit ends without onSuccess, so nothing counts as done and the form can be used again. A
 * visit with its own `onHttpException` that returns false (kit/data/use-list.ts) never comes here.
 */
export function useLimitToast(): void {
    useEffect(() => {
        return router.on('httpException', (event) => {
            const words = limitWords(event.detail.response);

            if (words !== null) {
                event.preventDefault();
                toast.error(words);
            }
        });
    }, []);
}
