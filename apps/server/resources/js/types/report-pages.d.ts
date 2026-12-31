// The reports of the staff and their files (plan-WP-24 decisions 6 to 11).
import type { Paginated } from '@/kit/data/list-query';

export type ReportUnit = 'count' | 'taka' | 'seconds' | 'day' | 'month' | null;

export type ReportColumn = {
    /** Its head: reports.column.{key} */
    key: string;
    /** null: text, shown as it is. */
    unit: ReportUnit;
    /** It has a sum under the rows. */
    adds: boolean;
};

/** A column that is not in the row is hidden because it is small. */
export type ReportRow = Record<string, string | number | null>;

export type AdminReportPage = {
    report: string;
    reports: { key: string; url: string }[];
    /** Whole months that are over, and only sums of them. */
    onlyMonths: boolean;
    from: string;
    to: string;
    maxDays: number;
    /** The smallest number that is shown to whoever sees sums only. */
    minCell: number | null;
    choices: {
        part: string;
        value: string | null;
        options: { value: string; label: string }[];
    }[];
    columns: ReportColumn[];
    asOf: string;
    rows: ReportRow[];
    hasMore: boolean;
    /** A sum that is not there is hidden. */
    sums: Record<string, number>;
    now: { key: string; unit: 'count' | 'taka' | 'seconds'; value: number }[];
    /** POST here with the same question and a format; null: no file for this person. */
    orderUrl: string | null;
};

export type ReportFileRow = {
    id: string;
    report: string;
    from: string;
    to: string;
    format: 'csv' | 'xlsx';
    state: 'queued' | 'running' | 'ready' | 'failed' | 'expired';
    failedReason: string | null;
    orderedAt: string;
    asOf: string | null;
    rows: number | null;
    expiresAt: string | null;
    url: string | null;
};

export type ReportFilesPage = { files: Paginated<ReportFileRow> };
