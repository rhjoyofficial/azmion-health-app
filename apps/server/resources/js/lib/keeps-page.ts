// A page that holds typed words, a recording or a picked time must stay when the server fails. With debug off the server answers a
// failed visit with the error page, and Inertia shows it in place of this one: everything typed is gone. So a write of such a
// page says so with a header, the server then sends the plain status (App\Http\Errors\ErrorPages), and the page tells it in words.
import type { VisitOptions } from '@inertiajs/core';

/** The same name as ErrorPages::KEEPS_PAGE; ErrorPagesTest compares the two. */
export const KEEPS_PAGE = 'X-Dorodi-Keeps-Page';

/** `onServerFailed`: our server, or the web server in front of it. Every other refusal goes its usual way. */
export function keepPage(
    options: VisitOptions,
    onServerFailed: () => void,
): VisitOptions {
    return {
        ...options,
        headers: { ...options.headers, [KEEPS_PAGE]: '1' },
        onHttpException: (response) => {
            if (response.status >= 500) {
                onServerFailed();

                return false;
            }

            return options.onHttpException?.(response);
        },
    };
}
