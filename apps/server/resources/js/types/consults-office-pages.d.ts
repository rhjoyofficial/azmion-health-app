// The pages of the office about calls (plan-WP-16, routes of doctor and office). Basis: R = the row of the route, D = a decision of the
// plan. Who: staff with `calls.quality.read` (list and one consult), staff with `booking.no_shows.override` (what waits). No page names
// the patient, the speciality or an illness.
import type { CallRole } from './calls-pages';

export type OfficeConsultStatus =
    | 'pending_payment'
    | 'waiting'
    | 'in_progress'
    | 'interrupted'
    | 'ended'
    | 'closed'
    | 'cancelled';

export type OfficeQuality = 'excellent' | 'good' | 'poor' | 'lost';

/** One consult of a day. Basis: R. */
export type OfficeConsultRow = {
    /** The number of the booking. */
    number: string;
    doctorName: string | null;
    startsAt: string | null;
    status: OfficeConsultStatus;
    /** How many rooms were opened. */
    rooms: number;
    togetherSeconds: number;
    breaks: number;
    /** Somebody wanted to come in and could not. */
    hasTried: boolean;
    /** The middle word of all minutes; null while the call runs and without numbers. Basis: D20. */
    quality: OfficeQuality | null;
    waitsForOffice: boolean;
    url: string;
};

export type OfficeConsultList = {
    data: OfficeConsultRow[];
    meta: { limit: number; has_more: boolean; next_cursor: string | null };
    links: { next: string | null };
};

export type OfficeConsultsPage = {
    consults: OfficeConsultList;
    /** Null for whoever may not answer. */
    waitingUrl: string | null;
};

export type OfficeRoom = {
    attempt: number;
    openedAt: string;
    /** From here on they heard each other. */
    gateOpenedAt: string | null;
    endedAt: string | null;
    endReason:
        | 'normal'
        | 'patient_dropped'
        | 'doctor_dropped'
        | 'network'
        | 'timeout'
        | 'service_down'
        | 'consent_refused'
        | 'consent_withdrawn'
        | 'time_limit'
        | 'before_gate'
        | null;
    togetherSeconds: number;
    people: {
        role: CallRole;
        joinedAt: string | null;
        leftAt: string | null;
        /** A doctor whose patient of "a doctor now" went on to another one. */
        isReplaced: boolean;
        /** "I could not come in", with the word of the browser. Basis: D11. */
        triedAt: string | null;
        triedReason:
            | 'no_microphone'
            | 'no_camera'
            | 'no_network'
            | 'no_browser'
            | 'no_service'
            | 'other'
            | null;
    }[];
    breaks: {
        party: 'patient' | 'doctor';
        at: string;
        backAt: string | null;
    }[];
};

export type OfficeMinute = {
    minute: string;
    role: CallRole;
    kbps: number | null;
    /** Lost packets in a thousand. */
    lost: number | null;
    delayMs: number | null;
    quality: OfficeQuality | null;
    hasPicture: boolean;
};

export type OfficeSummary = {
    kbps: number | null;
    lost: number | null;
    delayMs: number | null;
    quality: OfficeQuality | null;
    breaks: number;
    soundOnlySeconds: number;
    worstMinute: string | null;
    worstQuality: OfficeQuality | null;
};

export type OfficeConsultPage = {
    number: string;
    doctorName: string | null;
    startsAt: string | null;
    status: OfficeConsultStatus;
    startedAt: string | null;
    endedAt: string | null;
    togetherSeconds: number;
    outcome: 'enough' | 'not_enough' | null;
    waitsForOffice: boolean;
    /** Written when the call is over; null without a single minute. Basis: D20. */
    summary: OfficeSummary | null;
    rooms: OfficeRoom[];
    /** Times in which our server did not look: nobody can say what happened in them. Basis: D11. */
    holes: { from: string; until: string | null }[];
    minutes: OfficeMinute[];
};

export type OfficeWaitingConsult = {
    id: string;
    /** ended: nobody said whether it was enough. unjudged: nobody can say who was there. Basis: D11. */
    why: 'ended' | 'unjudged';
    number: string;
    doctorName: string | null;
    since: string;
    /** Longer than `calls.office_answer_hours`. */
    isLate: boolean;
    togetherSeconds: number;
    /** What the doctor answered after the clock had run out. Basis: D17. */
    statement: {
        isEnough: boolean;
        note: string | null;
        at: string | null;
    } | null;
    /** POST `{is_enough, reason}` with an Idempotency-Key; null: answered on the page of the booking. */
    answerUrl: string | null;
    bookingUrl: string | null;
    callUrl: string | null;
};

export type OfficeWaitingPage = {
    waiting: OfficeWaitingConsult[];
    hasMore: boolean;
    /** The consult a notice led to, whether it still waits or not. */
    asked: string | null;
};

export type OfficeConsultComponents = {
    'admin/consults/index': OfficeConsultsPage;
    'admin/consults/show': OfficeConsultPage;
    'admin/consults/waiting': OfficeWaitingPage;
};
