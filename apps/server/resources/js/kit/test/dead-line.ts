// The REAL Inertia router over a fake network, for the tests of a request without an answer: which
// events fire, and in which order, is Inertia's doing, so it is not mocked there. The test file itself
// gives the real router back (`vi.mock('@inertiajs/react', ...)`), then calls `useFakeNetwork()` once.
import type { Page } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import { beforeAll, beforeEach } from 'vite-plus/test';

type Answer = { status: number; data: string; headers: Record<string, string> };
type Reply = (path: string, method: string) => Promise<Answer>;

/** A page of the server; `errors` and the rest are its props. */
export const pageAnswer =
    (props: Record<string, unknown> = {}, status = 200): Reply =>
    (path) =>
        Promise.resolve({
            status,
            data: JSON.stringify({
                component: 'test',
                props: { errors: {}, ...props },
                url: path,
                version: null,
            }),
            headers: {
                'content-type': 'application/json',
                'x-inertia': 'true',
            },
        });

/** The line is dead, or it broke before the answer came: the browser cannot tell the two apart. */
export const noAnswer: Reply = () =>
    Promise.reject(new TypeError('Failed to fetch'));

/** An answer that is no page: the raw words of a server, or problem+json. */
export const rawAnswer =
    (status: number, json?: Record<string, unknown>): Reply =>
    () =>
        Promise.resolve({
            status,
            data: json ? JSON.stringify(json) : '<html>Server Error</html>',
            headers: {
                'content-type': json ? 'application/problem+json' : 'text/html',
            },
        });

export function useFakeNetwork(): {
    reply: Reply;
    /** Every request, "method path", in order. */
    sent: string[];
} {
    const network = { reply: noAnswer, sent: [] as string[] };

    beforeAll(() => {
        http.setClient({
            request: async (config) => {
                const { pathname } = new URL(
                    String(config.url),
                    'https://dorodi.test',
                );
                network.sent.push(`${config.method} ${pathname}`);

                return await network.reply(pathname, String(config.method));
            },
        });
        router.init({
            initialPage: {
                component: 'test',
                props: { errors: {} },
                url: '/start',
                version: null,
            } as unknown as Page,
            resolveComponent: () => null as never,
            swapComponent: () => Promise.resolve(),
        });
    });
    beforeEach(() => {
        network.reply = noAnswer;
        network.sent.length = 0;
        window.history.replaceState(window.history.state, '', '/start');
    });

    return network;
}
