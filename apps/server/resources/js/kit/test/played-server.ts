// A server that is only played, under the REAL client of Inertia: what is replaced is XMLHttpRequest, so a refusal (400 and up)
// travels through the client as it does in the app. A stand-in client would not show that: there a refusal is an error, not an answer.
import { vi } from 'vite-plus/test';

export type PlayedAnswer = {
    status?: number;
    /** A page of Inertia; without it `body` is sent as it is. */
    page?: object;
    body?: string;
    /** The content type of `body`; default HTML. */
    type?: string;
    /** A stale save (App\Core\Http\StaleWrite): 409, and the client opens this page anew with the options of the write. */
    staleOn?: string;
    /** `Inertia::location()`: 409, and the client gives the browser this address, outside of our pages. */
    sentTo?: string;
    /** The write itself went through or was refused, and the page the browser was sent on to failed: the answer is about that GET. */
    isAfterRedirect?: boolean;
    /** A slow line: the answer comes when this is done. "dies" = then the line is dead. */
    after?: Promise<'dies' | void>;
};

export type Asked = { method: string; path: string };

/** Until vi.unstubAllGlobals(). Gives the list of what was asked, in order. The headers are named in small letters. */
export function playServer(
    answer: (asked: Asked, headers: Record<string, string>) => PlayedAnswer,
): Asked[] {
    const all: Asked[] = [];

    class PlayedRequest {
        status = 0;
        responseText = '';
        upload = {};
        onload: (() => void) | null = null;
        onerror: (() => void) | null = null;
        onabort: (() => void) | null = null;
        private isOver = false;
        private asked: Asked = { method: 'GET', path: '/' };
        private headers: Record<string, string> = {};
        private headerLine = '';

        open(method: string, url: string) {
            this.asked = {
                method,
                path: new URL(url, window.location.origin).pathname,
            };
        }

        setRequestHeader(name: string, value: string) {
            this.headers[name.toLowerCase()] = value;
        }

        abort() {
            if (!this.isOver) {
                this.isOver = true;
                this.onabort?.();
            }
        }

        getAllResponseHeaders() {
            return this.headerLine;
        }

        send() {
            all.push(this.asked);
            const {
                staleOn,
                sentTo,
                status = staleOn === undefined && sentTo === undefined
                    ? 200
                    : 409,
                page,
                body = '',
                type = 'text/html',
                isAfterRedirect = false,
                after = Promise.resolve(),
            } = answer(this.asked, this.headers);

            // A test that plays it proves nothing: "it worked" was said about failed writes for weeks, and every test was green.
            if (
                page !== undefined &&
                status >= 400 &&
                this.asked.method !== 'GET' &&
                !isAfterRedirect
            ) {
                throw new Error(
                    `The real server never answers a failed write with a page (${this.asked.method} ${this.asked.path}, ${status}): use playedFailure().`,
                );
            }

            this.headerLine = [
                page !== undefined
                    ? 'x-inertia: true'
                    : staleOn !== undefined
                      ? `x-inertia-redirect: ${staleOn}`
                      : sentTo !== undefined
                        ? `x-inertia-location: ${sentTo}`
                        : `content-type: ${type}`,
                // App\Http\Middleware\SayWhatFailed. The web server in front does not say it.
                ...(status >= 400 && ![502, 504].includes(status)
                    ? [
                          `x-dorodi-failed: ${isAfterRedirect ? 'GET' : this.asked.method}`,
                      ]
                    : []),
            ].join('\r\n');
            this.status = status;
            this.responseText =
                page === undefined ? body : JSON.stringify(page);
            void after.then((how) => {
                if (this.isOver) {
                    return;
                }

                this.isOver = true;
                (how === 'dies' ? this.onerror : this.onload)?.();
            });
        }
    }

    vi.stubGlobal('XMLHttpRequest', PlayedRequest);

    return all;
}

/**
 * What the server says when it fails and debug is off (App\Http\Errors\ErrorPages, ErrorPagesTest, FailedWritesTest): a write gets the
 * plain status, and so does a visit that asks only for a part of the page. A visit to a page gets `page`, the error page, when the
 * status has one. 502 and 504 come from the web server in front, which knows no pages.
 */
export function playedFailure(
    { method }: Asked,
    headers: Record<string, string>,
    page: object,
    status = 500,
): PlayedAnswer {
    const isPlain =
        method !== 'GET' ||
        !STATUSES_WITH_A_PAGE.includes(status) ||
        'x-inertia-partial-data' in headers;

    return isPlain
        ? { status, body: '<h1>Server Error</h1>' }
        : { status, page };
}

/** ErrorPages::STATUSES. */
const STATUSES_WITH_A_PAGE = [403, 404, 500, 503];
