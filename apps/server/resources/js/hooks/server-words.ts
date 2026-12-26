// What is said outside the page itself: a flash, the title of a used-up limit, and which words belong to a failed answer or a dead
// line. Only the words: who shows them imports this file, and the toast is not carried along (kit/feedback/toast-region.tsx).
import { isBehindWrite, whoAsked } from '@/lib/who-asked';
import type { FlashToast } from '@/types/ui';

/** Told to the window when a page says a toast before the region is there (toast-region.tsx then loads it). */
export const EARLY_TOAST = 'dorodi:early-toast';

export type ServerWords = {
    tone: 'neutral' | 'success' | 'error';
    message: string;
    /** The same id = the words before it make room. */
    id?: string;
    duration?: number;
};

type FailedResponse = {
    status: number;
    data: unknown;
    headers: Record<string, unknown>;
};

/**
 * The words of a used-up limit: HTTP 429 with problem+json (App\Core\Http\RateLimits); null for any other answer. Also null when it
 * refused only the page behind a write: "too many tries" would be said about something that may be saved.
 */
export function limitWords(response: FailedResponse): string | null {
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

/** `feedback.failed_answer.*`. */
export type Failed = 'not_opened' | 'refused' | 'unknown';

/** Longer than another toast: three sentences, and it says what to do next. */
export const FAILED_TOAST = { id: 'failed-answer', duration: 15_000 };

type Teller = (response: FailedResponse | null) => boolean;

const tellers = new Set<Teller>();

/**
 * The frame of a signed-in page says on the page itself what it takes (kit/feedback/failed-writes.ts), and no message says it a
 * second time. Asked with the answer that failed, or with null for a dead line.
 */
export function tellOnThePage(tells: Teller): () => void {
    tellers.add(tells);

    return () => {
        tellers.delete(tells);
    };
}

const isTold = (response: FailedResponse | null) =>
    [...tellers].some((tells) => tells(response));

const isPage = ({ headers }: FailedResponse) =>
    Object.keys(headers).some((name) => name.toLowerCase() === 'x-inertia');

/**
 * What a message says about a failed answer; whoever says it stops the event, or Inertia shows its white box. Null: somebody else
 * says it (the frame of the page, the words of a limit), or it is the error page of an address that was opened.
 *
 * The server never answers a failed write with a page (App\Http\Errors\ErrorPages): for Inertia every page is a success, so the page
 * said "Saved" about nothing. One way is left: the write was sent on to a page (after a save, a refusal, a stale save), and that page
 * failed or was refused. That error page is held back too, and unless the save was stale nobody knows whether it was saved.
 */
export function failedAnswer(response: FailedResponse): Failed | null {
    if (isTold(response) || limitWords(response) !== null) {
        return null;
    }

    if (whoAsked(response) === 'page') {
        return isPage(response) ? null : 'not_opened';
    }

    return [403, 404].includes(response.status) && !isBehindWrite(response)
        ? 'refused'
        : 'unknown';
}

/** What a message says about a line that died; null: the frame of the page says it. */
export function deadLine(error: object): Failed | null {
    if (isTold(null)) {
        return null;
    }

    return whoAsked(error) === 'page' ? 'not_opened' : 'unknown';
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
