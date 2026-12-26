// What the server says outside the page itself: a flash, and the title of a used-up limit. Only the words:
// who shows them imports this file, and the toast is not carried along (kit/feedback/toast-region.tsx).
import { isBehindWrite } from '@/lib/who-asked';
import type { FlashToast } from '@/types/ui';

/** Told to the window when a page says a toast before the region is there (toast-region.tsx then loads it). */
export const EARLY_TOAST = 'dorodi:early-toast';

export type ServerWords = {
    tone: 'neutral' | 'success' | 'error';
    message: string;
};

/** The words of a used-up limit: HTTP 429 with problem+json (App\Core\Http\RateLimits); null for any other answer, and for one that refused only the page behind a write. */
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
        isBehindWrite(response) ||
        !String(type).includes('application/problem+json')
    ) {
        return null;
    }

    const { title } = (response.data ?? {}) as { title?: unknown };

    return typeof title === 'string' && title !== '' ? title : null;
}

/**
 * The words of a server flash (`Inertia::flash('toast', [...])`), already translated on the server.
 * Info and warning are neutral (Figma has three tones).
 */
export function flashWords(event: Event): ServerWords | null {
    const flash = (event as CustomEvent).detail?.flash;
    const data = flash?.toast as FlashToast | undefined;

    if (!data) {
        return null;
    }

    return {
        tone:
            data.type === 'success' || data.type === 'error'
                ? data.type
                : 'neutral',
        message: data.message,
    };
}
