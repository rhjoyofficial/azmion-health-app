// Which list is open: the server shows what waits when the address names no state.
import { usePage } from '@inertiajs/react';
import type { ReviewState } from '@/types/review-pages';

export function useListState(): ReviewState {
    const { url } = usePage();
    const [, query = ''] = url.split('?');

    return (new URLSearchParams(query).get('filter[state]') ??
        'waiting') as ReviewState;
}
