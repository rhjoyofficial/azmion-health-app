// A server that is only played, under the REAL client of Inertia: what is replaced is XMLHttpRequest, so a refusal (400 and up)
// travels through the client as it does in the app. A stand-in client would not show that: there a refusal is an error, not an answer.
import { vi } from 'vite-plus/test';

export type PlayedAnswer = {
    status?: number;
    /** A page of Inertia; without it `body` is sent as it is. */
    page?: object;
    body?: string;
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
        private isPage = false;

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
            return this.isPage ? 'x-inertia: true' : 'content-type: text/html';
        }

        send() {
            all.push(this.asked);
            const {
                status = 200,
                page,
                body = '',
                after = Promise.resolve(),
            } = answer(this.asked, this.headers);

            this.status = status;
            this.isPage = page !== undefined;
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
 * What the server says when it fails and debug is off (App\Http\Errors\ErrorPages, ErrorPagesTest): ANOTHER page of Inertia, unless
 * the write asked with the header to keep its own, or only a part of the page was asked for. 502 and 504 come from the web server in front, which knows no pages.
 */
export function playedFailure(
    { method }: Asked,
    headers: Record<string, string>,
    page: object,
    status = 500,
): PlayedAnswer {
    const isPlain =
        status === 502 ||
        status === 504 ||
        'x-inertia-partial-data' in headers ||
        (method !== 'GET' && 'x-dorodi-keeps-page' in headers);

    return isPlain
        ? { status, body: '<h1>Server Error</h1>' }
        : { status, page };
}
