// The props contract of the notice centre (plan-WP-15 decision 16), read by NoticeCentreTest. One page for patients,
// doctors and staff: `shared/notices/patient`, `/console` and `/admin` get the same props.
import type { Paginated } from '@/kit/data/list-query';

/** One notice. Who sees it: the login it was sent to, nobody else. */
export type NoticeRow = {
    id: string;
    /** When it was written, ISO 8601 in UTC to the microsecond: the page puts rows together by it. */
    at: string;
    title: string | null;
    /** Null: the reader may no longer see whom or what it is about. Only the title and the time are left then. */
    body: string | null;
    /** The page it leads to on this website. Null: there is none, or the reader may no longer open it. */
    href: string | null;
    isRead: boolean;
};

export type NoticesPage = {
    /** Not `notices`: that is a shared prop of every page (the banner after a recovery code). */
    list: Paginated<NoticeRow>;
    /** 100 stands for a hundred or more. */
    unread: number;
    /** When this answer was made. It goes back with "all", so that a notice that came later stays unread. */
    asOf: string;
    readUrl: string;
};
