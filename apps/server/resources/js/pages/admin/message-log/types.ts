// The props of the message log (plan-WP-15 decision 18), as ListMessages gives them: never the words of a message.
import type { Paginated } from '@/kit/data/list-query';

export type MessageLogRow = {
    id: string;
    at: string;
    channel: 'sms' | 'email';
    template: string;
    name: string;
    /** Masked; null: it has not left, so its number is not read yet, or the account is deleted (the next line). */
    to: string | null;
    is_receiver_erased: boolean;
    status: string;
    reason: string | null;
    parts: number | null;
};

export type MessageLogPage = {
    /** Null: the search is over, and the whole list would look like its answer. */
    rows: Paginated<MessageLogRow> | null;
    /** The masked number the list is about. */
    searchedFor: string | null;
    isSearchOver: boolean;
    statuses: string[];
    templates: { key: string; name: string }[];
    reasons: string[];
    searchUrl: string;
    allUrl: string;
};
