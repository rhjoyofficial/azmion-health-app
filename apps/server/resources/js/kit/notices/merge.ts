// The notice centre asks for the newest rows again and again while older pages are open below them. Two answers can overtake each
// other, so an answer is never "the one I asked for": its rows say where they belong.
import type { Paginated } from '@/kit/data/list-query';
import type { NoticeRow } from '@/types/notices-pages';

export type Shown = {
    rows: NoticeRow[];
    /** The cursor of what comes below the last row; null: nothing. */
    next: string | null;
};

/** Newest first, as the server sorts: by the time, then by the id. */
const isNewer = (one: NoticeRow, other: NoticeRow): boolean =>
    one.at === other.at ? one.id > other.id : one.at > other.at;

const nextOf = ({ meta }: Paginated<NoticeRow>): string | null =>
    'next_cursor' in meta && meta.has_more ? meta.next_cursor : null;

export const firstShown = (page: Paginated<NoticeRow>): Shown => ({
    rows: page.data,
    next: nextOf(page),
});

export function withPage(shown: Shown, page: Paginated<NoticeRow>): Shown {
    const top = shown.rows[0];
    const bottom = shown.rows.at(-1);
    const last = page.data.at(-1);

    if (!top || !bottom) {
        return firstShown(page);
    }

    if (!last) {
        return { ...shown, next: null };
    }

    // So many new ones that rows are missing between them and the old ones: start again from the top.
    if (isNewer(last, top) && nextOf(page) !== null) {
        return firstShown(page);
    }

    const fresh = new Set(page.data.map((row) => row.id));
    const rows = [
        ...shown.rows.filter((row) => !fresh.has(row.id)),
        ...page.data,
    ].sort((one, other) => (isNewer(one, other) ? -1 : 1));

    return {
        rows,
        next: isNewer(last, bottom) ? shown.next : nextOf(page),
    };
}
