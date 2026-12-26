// The picture and the original PDF come by signed links that live a few minutes (plan-WP-18 decision
// 14). This asks for new ones when somebody USES a link that is about to end: turns a page, presses
// Download. It never asks by itself on a clock: every request counts as activity (IdleTimeout), so
// a clock would keep a phone signed in for as long as the page lies open.
import { router } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import { useEffect, useRef, useState } from 'react';
import { useOtherPageAtTop } from '@/lib/open-at-top';
import { countFromNow } from '@/lib/time-gone';
import type { VaultItemPageProps } from '@/types/vault-pages';

/**
 * What one answer must bring together. `own` holds the version of the paper: with the old name beside a new
 * version, a save would write the old words over the new ones and the server could not refuse it.
 */
const together = {
    pages: ['pages'],
    own: ['own', 'title', 'kind', 'occurredOn'],
} satisfies Record<string, (keyof VaultItemPageProps)[]>;

export function useFreshLinks(
    /** The props with the links: a new object means new links. */
    links: unknown,
    linkMinutes: number,
    /** The server says no to a reader who had the page open: hidden, deleted, or the right has ended. */
    onGone: () => void,
) {
    const openAtTop = useOtherPageAtTop();
    const age = useRef<() => number>(() => 0);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        age.current = countFromNow();
    }, [links]);

    const refresh = (
        only: keyof typeof together,
        then?: (page: Page) => void,
        /** The request is over, however it ended. */
        ended?: () => void,
    ) => {
        setFailed(false);
        router.reload({
            only: together[only],
            onStart: () => setBusy(true),
            onFinish: () => {
                setBusy(false);
                ended?.();
            },
            onSuccess: (page) => {
                openAtTop(page);
                then?.(page);
            },
            onHttpException: ({ status }) => {
                if (status === 403 || status === 404) {
                    onGone();
                } else {
                    setFailed(true);
                }

                return false;
            },
            onNetworkError: () => {
                setFailed(true);

                return false;
            },
        });
    };

    return {
        /** One minute before their end the links are not used any more. */
        old: () => age.current() >= (linkMinutes - 1) * 60 * 1000,
        refresh,
        busy,
        failed,
        /** The person went on: the failure of the last request is not about what they see now. */
        forget: () => setFailed(false),
    };
}

/** Starts a download without leaving the page: the server sends the file as an attachment. */
export function download(url: string): void {
    const link = document.createElement('a');
    link.href = url;
    link.click();
}
