// A server that is only played, under the REAL client of Inertia: what is replaced is XMLHttpRequest, so a refusal (400 and up)
// travels through the client as it does in the app. A stand-in client would not show that: there a refusal is an error, not an answer.
import { vi } from 'vite-plus/test';

export type PlayedAnswer = {
    status?: number;
    /** A page of Inertia; without it `body` is sent as it is. */
    page?: object;
    body?: string;
};

export type Asked = { method: string; path: string };

/** Until vi.unstubAllGlobals(). Gives the list of what was asked, in order. */
export function playServer(answer: (asked: Asked) => PlayedAnswer): Asked[] {
    const all: Asked[] = [];

    class PlayedRequest {
        status = 0;
        responseText = '';
        upload = {};
        onload: (() => void) | null = null;
        private asked: Asked = { method: 'GET', path: '/' };
        private isPage = false;

        open(method: string, url: string) {
            this.asked = {
                method,
                path: new URL(url, window.location.origin).pathname,
            };
        }

        setRequestHeader() {}

        abort() {}

        getAllResponseHeaders() {
            return this.isPage ? 'x-inertia: true' : 'content-type: text/html';
        }

        send() {
            all.push(this.asked);
            const { status = 200, page, body = '' } = answer(this.asked);

            this.status = status;
            this.isPage = page !== undefined;
            this.responseText =
                page === undefined ? body : JSON.stringify(page);
            queueMicrotask(() => this.onload?.());
        }
    }

    vi.stubGlobal('XMLHttpRequest', PlayedRequest);

    return all;
}
