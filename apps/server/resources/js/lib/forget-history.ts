// A phone that a family shares: when the session is over, the Back button must not show the pages of before. Inertia keeps them
// encrypted in the history of the browser (config/inertia.php, 'history'), and clearHistory() throws the key away.
//
// The server says it with its sign-in page. An answer that never becomes a page (a refused save, a list, a plain request) says it
// too, and the page stays open: so the rule stands here, once, for every answer of the whole app. It reads and changes nothing
// else. The page, the typed words and the answer itself stay as they are. Which answers count is listed in the test.
import { http, router } from '@inertiajs/react';
import type { HttpResponse } from '@inertiajs/core';

/** The sign-in page of every area. */
export const SIGN_IN_PAGES = [
    'patient/auth/sign-in',
    'console/auth/sign-in',
    'admin/auth/sign-in',
];

/** The addresses of the same pages (bootstrap/app.php, redirectGuestsTo). */
const SIGN_IN_ADDRESS = /^\/(app|console|admin)\/sign-in$/;

/** 401: nobody is signed in, or the login of this device was ended. 419: the cookies of the session are gone. */
const isOver = (status: number) => status === 401 || status === 419;

type SignInPage = { component: string; props?: { notice?: string | null } };

/** The sign-in page in an answer, or null for any other answer. */
export function signInPageOf({ data }: HttpResponse): SignInPage | null {
    // Most answers are large pages of something else: they are not read twice.
    if (typeof data !== 'string' || !data.includes('sign-in')) {
        return null;
    }

    try {
        const page = JSON.parse(data) as Partial<SignInPage>;

        return page.component !== undefined &&
            SIGN_IN_PAGES.includes(page.component)
            ? (page as SignInPage)
            : null;
    } catch {
        return null;
    }
}

export const isSignInPage = (response: HttpResponse): boolean =>
    signInPageOf(response) !== null;

/** Where the person of this page signs in. */
export function signInAddress(): string {
    const [, area = ''] = window.location.pathname.split('/');

    return `/${['console', 'admin'].includes(area) ? area : 'app'}/sign-in`;
}

/** The clock of the page has run out (kit/auth/session-timeout-dialog.tsx): also when no answer can come any more. */
export function forgetAtTheEnd(): void {
    router.clearHistory();
}

/** The pages that keep themselves when the sign-in page comes, and say so in their own place. */
let keepers = 0;

export const keepsItself = (): boolean => keepers > 0;

/** For one visit of such a page. The answer ends it. */
export function keepMyself(): () => void {
    keepers += 1;

    return () => {
        keepers -= 1;
    };
}

/** For every answer to the client of Inertia: visits, reloads, prefetches, forms. Called once, by kit/theme/kit-root.tsx. */
export function forgetHistoryWhenTheSessionIsOver(): void {
    http.onResponse((response) => {
        if (isSignInPage(response)) {
            router.clearHistory();
        }

        return response;
    });
    // The client gives a refusal (400 and up) to nobody who listens for answers: it is an error there.
    http.onError((error) => {
        if ('response' in error && isOver(error.response.status)) {
            router.clearHistory();
        }
    });
}

/** For every fetch() of our own that asks the server for something of a person. True when the answer says that the session is over. */
export function noteAnswer(response: Response): boolean {
    const { pathname } = new URL(response.url || '/', window.location.origin);

    // The routes of the phone app know only tokens: their 401 says nothing about the session of the browser.
    if (pathname.startsWith('/api/')) {
        return false;
    }

    // fetch() follows the way to the sign-in page by itself, and what comes back is a 200.
    if (
        isOver(response.status) ||
        (response.redirected && SIGN_IN_ADDRESS.test(pathname))
    ) {
        router.clearHistory();

        return true;
    }

    return false;
}

/**
 * For a fetch() with `redirect: 'manual'`: the browser says that the address sends on, and hides where to. Only for an address
 * that sends on for no other reason than the end of the login. True when it did.
 */
export function noteRedirect(response: Response): boolean {
    if (response.type !== 'opaqueredirect') {
        return false;
    }

    router.clearHistory();

    return true;
}
