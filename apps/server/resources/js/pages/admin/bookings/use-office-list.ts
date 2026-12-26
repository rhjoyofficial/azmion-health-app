// The rows of the office list with "Load more". The kit's useCursorList builds its next address from
// the page and sends no header; a search for a phone stands only in a header (plan-WP-12 decision 46),
// so each visit here takes the address of the server and says the word again.
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { MAX_LIMIT } from '@/kit/data/list-query';
import { useNextPage } from '@/lib/next-page';
import type { BookingListPage, OfficeBookingRow } from '@/types/booking-pages';

export const SEARCH_HEADER = 'X-Dorodi-Search';

/** A header holds bytes: Bangla digits travel percent-encoded. */
export function searchHeaders(word: string | null): Record<string, string> {
    return word === null ? {} : { [SEARCH_HEADER]: encodeURIComponent(word) };
}

export function useOfficeList(
    page: BookingListPage<OfficeBookingRow>,
    headers: Record<string, string>,
) {
    const { url } = usePage();
    const nextPage = useNextPage();
    const [view, setView] = useState({ source: page, rows: page.data });
    const [appending, setAppending] = useState(false);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);

    if (view.source !== page) {
        setView({
            source: page,
            rows: appending ? [...view.rows, ...page.data] : page.data,
        });
        setAppending(false);
        setFailed(false);
    }

    const stop = () => {
        setAppending(false);
        setFailed(true);

        return false as const;
    };
    const visit = (address: string) =>
        router.get(
            address,
            {},
            nextPage({
                headers,
                only: ['bookings'],
                preserveState: true,
                preserveUrl: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
                onCancel: () => setAppending(false),
                onHttpException: stop,
                onNetworkError: stop,
            }),
        );
    const { next } = page.links;

    return {
        rows: view.rows,
        hasMore: next !== null,
        loading,
        failed,
        loadMore: () => {
            if (next !== null) {
                setAppending(true);
                setFailed(false);
                visit(next);
            }
        },
        /** After a write only the first page came back: ask for as many rows as stood here. */
        keepLength: () => {
            const length = Math.min(view.rows.length, MAX_LIMIT);

            if (length > page.meta.limit) {
                const address = new URL(url, window.location.origin);
                address.searchParams.set('limit', String(length));
                visit(`${address.pathname}${address.search}`);
            }
        },
    };
}
