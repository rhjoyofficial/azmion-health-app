// The props of the page of deletions (plan-WP-25, AD-58), as ShowDeletions gives them: ids, kinds and rules, never whose row it was.
import type { Paginated } from '@/kit/data/list-query';

export type DeletionRun = {
    id: string;
    status: 'counted' | 'running' | 'done' | 'stopped' | 'failed';
    reason: string | null;
    startedAt: string;
    due: number;
    held: number;
    deleted: number;
    releasedAt: string | null;
    releasedByName: string | null;
    releaseReason: string | null;
    /** Only while the brake holds the run, and only for somebody who may release it. */
    releaseUrl: string | null;
};

export type DeletionRule = {
    rule: string;
    keeps: number;
    unit: 'days' | 'years';
    dueNext: number;
    heldNext: number;
    /** Null: it has not run yet. */
    last: DeletionRun | null;
};

export type DeletionRow = {
    id: string;
    at: string;
    kind: string;
    recordId: string;
    method: 'deleted' | 'anonymised' | 'tombstoned';
    rule: string;
    ruleValue: string;
    files: number;
};

export type DeletionsPage = {
    rules: DeletionRule[];
    rows: Paginated<DeletionRow>;
    kinds: string[];
    ruleKeys: string[];
    nextNight: string;
    reasonMin: number;
};
