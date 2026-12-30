// The props of the pages of a report after a consult (plan-WP-17 decision 39). HEALTH DATA of one person: the own side and the doctor it
// was sent to, nobody else. A paper that is gone, hidden from this reader or no longer shared is not in `papers`, and nothing says so.
import type { Paginated } from '@/kit/data/list-query';

export type RxReportPaper = { title: string; url: string };

export type RxReport = {
    sentAt: string;
    dueAt: string;
    answeredAt: string | null;
    notes: { text: string; at: string }[];
    papers: RxReportPaper[];
    /** Null: not answered yet, or only a visit was offered. */
    answer: { text: string; doctor: string; number: string } | null;
    offersVisit: boolean;
};

export type RxReportChoice = {
    id: string;
    kind: string;
    title: string;
    occurredOn: string;
};

/** The page that sends: GET /app/consults/{consult}/report. */
export type RxReportNewPage = {
    barName: string | null;
    person: { name: string };
    /** Null: the days of sending are over. */
    until: string | null;
    /** How long the doctor can open the papers. Null: `answerHours` from the sending on, because the window ends before that. */
    sharedUntil: string | null;
    papers: Paginated<RxReportChoice>;
    maxPapers: number;
    noteMax: number;
    answerHours: number;
    /** What was sent before; more papers go to the same report. */
    sentUrl: string | null;
    sendUrl: string;
    uploadUrl: string;
    bookUrl: string;
};

/** GET /app/reports/{chat}. */
export type RxReportPage = {
    barName: string | null;
    person: { name: string };
    report: RxReport;
    /** Null: answered, or the days of sending are over. */
    moreUrl: string | null;
    bookUrl: string;
    listUrl: string;
};

export type RxWaitingReport = {
    id: string;
    name: string;
    sentAt: string;
    dueAt: string;
    isLate: boolean;
    url: string;
};

/** GET /console/reports: what waits for the answer of this doctor. */
export type RxReportDeskPage = { reports: Paginated<RxWaitingReport> };

/** GET /console/reports/{chat}. */
export type RxReportAnswerPage = {
    patient: { name: string };
    report: RxReport;
    textMax: number;
    /** Null: answered already. */
    answerUrl: string | null;
    consultUrl: string;
    listUrl: string;
};
