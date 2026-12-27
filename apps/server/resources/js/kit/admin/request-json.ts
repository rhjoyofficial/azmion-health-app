// The few admin calls that answer JSON instead of an Inertia page (plan-WP-09 admin-pages.d.ts):
// the setting preview, the scope-target search, the brand preview, the logo and CMS image uploads.
// Same session and CSRF rules as every web route: the XSRF-TOKEN cookie Laravel sets goes back
// as the X-XSRF-TOKEN header. Nothing is cached, nothing is retried, no URL is built here (each
// URL arrives as a page prop).
import { searchHeaders } from '@/kit/data/list-search';
import { noteAnswer } from '@/lib/forget-history';

export type JsonFailure = {
    ok: false;
    status: number;
    /** The first message per field of a 422 (Laravel's `errors`), else empty. */
    errors: Record<string, string>;
    /** The problem code of a problem+json answer (`step_up_required`, `stale_write` ...). */
    code: string | null;
    message: string | null;
    /** What else a problem+json answer says, for example how much of a film is there. */
    facts?: Record<string, unknown>;
};

export type JsonResult<T> = { ok: true; status: number; data: T } | JsonFailure;

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

/** The same rule for an answer that did not come from fetch(). */
export const noteStatus = (status: number) =>
    noteAnswer(new Response(null, { status }));

/** Also for a call that fetch cannot make: a piece of a film goes with XMLHttpRequest, which tells how far it is. */
export function xsrfToken(): string | null {
    const match = document.cookie
        .split(';')
        .map((part) => part.trim())
        .find((part) => part.startsWith('XSRF-TOKEN='));

    return match ? decodeURIComponent(match.slice('XSRF-TOKEN='.length)) : null;
}

function firstMessages(errors: unknown): Record<string, string> {
    if (typeof errors !== 'object' || errors === null) {
        return {};
    }

    return Object.fromEntries(
        Object.entries(errors as Record<string, unknown>).flatMap(
            ([field, value]) => {
                const first = Array.isArray(value) ? value[0] : value;

                return typeof first === 'string' ? [[field, first]] : [];
            },
        ),
    );
}

/** Statuses the framework answers by itself, in English; 5xx too. */
const WORDS_OF_THE_FRAMEWORK = [401, 403, 404, 405, 413, 419];
/** The members of a problem+json answer that are not of every one. */
function factsOf(json: unknown): Pick<JsonFailure, 'facts'> {
    const usual = 'type title status detail instance code errors message';
    const facts = Object.entries(json as Record<string, unknown>).filter(
        ([name]) => !usual.split(' ').includes(name),
    );

    return facts.length === 0 ? {} : { facts: Object.fromEntries(facts) };
}

/** A failure without a word of the server: the caller shows its own. */
const refusal = (status: number): JsonFailure => ({
    ok: false,
    status,
    errors: {},
    code: null,
    message: null,
});

/** One JSON call. A body that is FormData goes as multipart (uploads), anything else as JSON. */
export async function requestJson<T>(
    url: string,
    {
        method = 'POST',
        body,
        search,
        signal,
        headers: more = {},
    }: {
        method?: Method;
        body?: Record<string, unknown> | FormData;
        /** A private search word: it goes as the header of kit/data/list-search.ts, never in `url`. */
        search?: string;
        signal?: AbortSignal;
        headers?: Record<string, string>;
    } = {},
): Promise<JsonResult<T>> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...searchHeaders(search).headers,
        ...more,
    };
    const token = xsrfToken();

    if (token) {
        headers['X-XSRF-TOKEN'] = token;
    }

    let payload: BodyInit | undefined;

    if (body instanceof FormData) {
        payload = body;
    } else if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        payload = JSON.stringify(body);
    }

    let response: Response;

    try {
        response = await fetch(url, {
            method,
            headers,
            body: payload,
            credentials: 'same-origin',
            cache: 'no-store',
            signal,
        });
    } catch {
        return refusal(0);
    }

    // fetch() went on to the sign-in page: a 200, but no answer to what was asked.
    if (noteAnswer(response) && response.ok) {
        return refusal(401);
    }

    let text: string;

    try {
        text = await response.text();
    } catch {
        // The line died in the middle of the answer.
        return refusal(response.ok ? 0 : response.status);
    }

    let json: unknown = null;

    try {
        json = text === '' ? null : JSON.parse(text);
    } catch {
        // A page instead of data is no success, whatever its status says.
        if (response.ok) {
            return refusal(response.status);
        }
    }

    if (response.ok) {
        return { ok: true, status: response.status, data: json as T };
    }

    const problem = (json ?? {}) as {
        errors?: unknown;
        code?: unknown;
        type?: unknown;
        message?: unknown;
        title?: unknown;
        detail?: unknown;
    };
    const message = [problem.detail, problem.message, problem.title].find(
        (value): value is string => typeof value === 'string' && value !== '',
    );
    const code = typeof problem.code === 'string' ? problem.code : null;
    // Laravel's own words are for programmers ("CSRF token mismatch.", "Server Error"). Ours come with a code.
    const isForPeople =
        code !== null ||
        (response.status < 500 &&
            !WORDS_OF_THE_FRAMEWORK.includes(response.status));

    return {
        ok: false,
        status: response.status,
        errors: firstMessages(problem.errors),
        code,
        message: isForPeople ? (message ?? null) : null,
        ...(code === null ? {} : factsOf(json)),
    };
}
