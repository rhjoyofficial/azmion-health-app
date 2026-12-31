// The props of the audit log and of the looks at recordings (plan-WP-24 decisions 18 and 19), as the server gives them.
import type { AuditChange } from '@/kit/data/audit-trail';
import type { Paginated } from '@/kit/data/list-query';

export type AuditRow = {
    id: string;
    occurredAt: string;
    action: string;
    actor: {
        /** patient: nothing says which one. */
        kind: 'user' | 'patient' | 'system';
        id: string | null;
        label: string | null;
        role: string | null;
    };
    /** The id is null for a person. */
    thing: { kind: string; id: string | null };
    reason: string | null;
    /** Also when its words are not shown here, because they can name a patient. */
    hasReason: boolean;
    /** Empty for a thing of a patient. */
    changes: AuditChange[];
};

export type AuditAsked = {
    from: string;
    to: string;
    actor: string | null;
    actorName: string | null;
    action: string | null;
    kind: string | null;
    id: string | null;
};

export type AuditPage = {
    /** Null: nobody has searched yet, or the search is over. */
    rows: Paginated<AuditRow> | null;
    asked: AuditAsked | null;
    isOver: boolean;
    /** The medical lead: a reason for each search, and clinical things only. */
    needsReason: boolean;
    mostDays: number;
    kinds: string[];
    staff: { id: string; name: string }[];
    searchUrl: string;
};

export type RecordingViewsPage = {
    /** YYYY-MM */
    month: string;
    previousUrl: string;
    nextUrl: string | null;
    rows: {
        data: {
            staff: string;
            basis: string;
            views: number;
            recordings: number;
            undecided: number;
        }[];
    };
    beforeUrl: string | null;
    moreUrl: string | null;
};
