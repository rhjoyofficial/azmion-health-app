// The rows of the notice centre, kept fresh (plan-WP-15 decision 16): asked again when the live line says that there is news, every
// minute while somebody can see the page, and at once when they come back to it. So the page needs the live line only to be quicker.
// It never asks once the page is left: the answer may be another page (a new text to accept), and that would take the person away
// from what they do there.
import { router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import { useOtherPageAtTop } from '@/lib/open-at-top';
import { countFromNow } from '@/lib/time-gone';
import type { NoticesPage } from '@/types/notices-pages';
import { firstShown, withPage } from './merge';

const EVERY_MS = 60_000;
/** How often the page looks at its clock, and how long it waits for more news of one burst. */
const LOOK_MS = 5_000;
const BURST_MS = 400;
/** A question, older notices or a marking on a dead line may hang for minutes. A marking that was ended may have arrived: a second one does no harm. */
const HANGS_MS = 10_000;

const FRESH = ['list', 'unread', 'asOf', 'unreadNotices'];

export function useNotices({ list, unread, asOf, readUrl }: NoticesPage) {
    const page = usePage();
    const openAtTop = useOtherPageAtTop();
    const [view, setView] = useState({ source: list, ...firstShown(list) });
    const [arrived, setArrived] = useState(0);
    /** Marked here; the server may not have answered yet. */
    const [marked, setMarked] = useState<ReadonlySet<string>>(new Set());
    const [saving, setSaving] = useState(0);
    const [saveFailed, setSaveFailed] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const [moreFailed, setMoreFailed] = useState(false);

    if (view.source !== list) {
        const next = withPage(view, list);
        const top = view.rows[0];
        const above = top ? next.rows.findIndex((row) => row.id === top.id) : 0;

        setView({ source: list, ...next });
        // Not found: so many new ones that the old rows are gone from the screen.
        setArrived(above === -1 ? next.rows.length : above);
    }

    /** The question that is under way; `end` drops it. */
    const asking = useRef<{ end: () => void }>(undefined);
    const isLeft = useRef(false);
    const askAgain = useRef(false);
    const age = useRef(countFromNow());
    const openAtTopNow = useRef(openAtTop);
    const refreshNow = useRef<() => void>(undefined);

    const refresh = useCallback(() => {
        if (isLeft.current) {
            return;
        }

        if (asking.current) {
            askAgain.current = true;

            return;
        }

        let cancel = () => {};
        let isDropped = false;
        const question = {
            end: () => {
                isDropped = true;
                cancel();
            },
        };
        const limit = setTimeout(question.end, HANGS_MS);
        asking.current = question;
        age.current = countFromNow();
        router.reload({
            only: FRESH,
            // The page asks, not the person: it is no activity and keeps nobody signed in (IdleTimeout).
            headers: { 'X-Dorodi-Poll': '1' },
            onSuccess: (answer) => openAtTopNow.current(answer),
            onCancelToken: (token) => {
                cancel = token.cancel;
            },
            onCancel: () => {
                // Not by us: Inertia ends it because the page is being left.
                if (!isDropped) {
                    askAgain.current = false;
                }
            },
            // The next look asks again; the rows on the screen stay.
            onHttpException: () => false,
            onNetworkError: () => false,
            onFinish: () => {
                clearTimeout(limit);
                asking.current = undefined;

                if (askAgain.current) {
                    askAgain.current = false;
                    refreshNow.current?.();
                }
            },
        });
    }, []);

    useEffect(() => {
        openAtTopNow.current = openAtTop;
        refreshNow.current = refresh;
    });

    useEffect(() => {
        const look = () => {
            if (!document.hidden && age.current() >= EVERY_MS) {
                refresh();
            }
        };
        const comeBack = () => {
            // A phone that was in another app has often lost the line of the question.
            if (!document.hidden && asking.current) {
                askAgain.current = true;
                asking.current.end();
            } else {
                look();
            }
        };
        const clock = window.setInterval(look, LOOK_MS);
        document.addEventListener('visibilitychange', comeBack);
        // The history brings the old rows back without asking anybody.
        const stop = router.on('navigate', ({ detail }) => {
            if (detail.type === 'history') {
                refresh();
            }
        });

        return () => {
            window.clearInterval(clock);
            document.removeEventListener('visibilitychange', comeBack);
            stop();
        };
    }, [refresh]);

    const burst = useRef<ReturnType<typeof setTimeout>>(undefined);
    const news = useCallback(() => {
        clearTimeout(burst.current);
        burst.current = setTimeout(refresh, BURST_MS);
    }, [refresh]);

    useEffect(() => {
        isLeft.current = false;

        return () => {
            isLeft.current = true;
            clearTimeout(burst.current);
        };
    }, []);

    /** A second press can come before the page is drawn with `loadingMore`. */
    const isAskingMore = useRef(false);
    const loadMore = () => {
        if (view.next === null || isAskingMore.current) {
            return;
        }

        isAskingMore.current = true;
        let cancel = () => {};
        const failed = () => {
            setMoreFailed(true);

            return false as const;
        };
        const limit = setTimeout(() => {
            failed();
            cancel();
        }, HANGS_MS);

        router.reload({
            data: { cursor: view.next },
            only: ['list'],
            preserveUrl: true,
            onStart: () => {
                setLoadingMore(true);
                setMoreFailed(false);
            },
            onCancelToken: (token) => {
                cancel = token.cancel;
            },
            onSuccess: openAtTop,
            onHttpException: failed,
            onNetworkError: failed,
            onFinish: () => {
                clearTimeout(limit);
                isAskingMore.current = false;
                setLoadingMore(false);
            },
        });
    };

    const send = async (ids: string[], body: Record<string, unknown>) => {
        setMarked((before) => new Set([...before, ...ids]));
        setSaveFailed(false);
        setSaving((count) => count + 1);
        const ended = new AbortController();
        const limit = setTimeout(() => ended.abort(), HANGS_MS);
        const answer = await requestJson(readUrl, {
            body,
            signal: ended.signal,
        });
        clearTimeout(limit);
        setSaving((count) => count - 1);

        if (answer.ok) {
            refresh();

            return;
        }

        setSaveFailed(true);
        setMarked(
            (before) => new Set([...before].filter((id) => !ids.includes(id))),
        );
    };

    const rows = view.rows.map((row) =>
        marked.has(row.id) ? { ...row, isRead: true } : row,
    );

    return {
        rows,
        unread,
        arrived,
        saving: saving > 0,
        saveFailed,
        markRead: (id: string) => void send([id], { ids: [id] }),
        markAllRead: () =>
            void send(
                rows.filter((row) => !row.isRead).map((row) => row.id),
                { all: true, up_to: asOf },
            ),
        hasMore: view.next !== null,
        loadMore,
        loadingMore,
        moreFailed,
        news,
        userId: page.props.auth?.user?.id ?? null,
    };
}
