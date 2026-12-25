// The server of `pnpm test:browser` answers three addresses as our own server does when a login is over: a real 302, and the
// sign-in page behind it. A stand-in for fetch() cannot show what a browser makes of a redirect.
import type { Plugin } from 'vite-plus';

/** Sends on to the sign-in page of the admin panel, as `auth`, `device-session` and `idle` do. */
export const LOGIN_IS_OVER = '/__test/login-is-over';

export const SIGN_IN = '/admin/sign-in';

export function answersOfOurServer(): Plugin {
    return {
        name: 'answers-of-our-server',
        configureServer(server) {
            server.middlewares.use((request, response, next) => {
                const path = request.url?.split('?')[0];

                if (path === LOGIN_IS_OVER) {
                    response.writeHead(302, { Location: SIGN_IN }).end();
                } else if (path === SIGN_IN) {
                    response
                        .writeHead(200, { 'Content-Type': 'text/html' })
                        .end('<!doctype html><title>Sign in</title>');
                } else {
                    next();
                }
            });
        },
    };
}
