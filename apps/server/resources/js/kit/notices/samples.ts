// Sample notices for the tests of the notice centre.
import type { NoticeRow, NoticesPage } from '@/types/notices-pages';

export const notice = (
    minute: number,
    over: Partial<NoticeRow> = {},
): NoticeRow => ({
    id: `0194d2a0-0000-7000-8000-${String(minute).padStart(12, '0')}`,
    at: `2027-01-15T05:${String(minute).padStart(2, '0')}:00.000000Z`,
    title: `Notice ${minute}`,
    body: `Text ${minute}`,
    href: null,
    isRead: false,
    ...over,
});

/** The rows of these minutes, newest first. */
export const rowsOf = (from: number, to: number): NoticeRow[] =>
    Array.from({ length: from - to + 1 }, (_, step) => notice(from - step));

export const pageOf = (data: NoticeRow[], next: string | null = null) => ({
    data,
    meta: { limit: 20, has_more: next !== null, next_cursor: next },
    links: {},
});

export const centre = (
    data: NoticeRow[],
    over: Partial<NoticesPage> = {},
): NoticesPage => ({
    list: pageOf(data),
    unread: data.filter((row) => !row.isRead).length,
    asOf: '2027-01-15T06:00:00.000000Z',
    readUrl: '/app/notices/read',
    ...over,
});
