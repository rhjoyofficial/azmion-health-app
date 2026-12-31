// The props contracts of complaints (plan-WP-15, 15b), read by the tests of the controllers through SupportPagesContract. A time is ISO
// 8601 in UTC. What a reader may not see is null, never an empty text.
import type { Paginated } from '@/kit/data/list-query';
import type { HelpLine } from './booking-pages';

export type ComplaintTopic =
    | 'doctor_conduct'
    | 'staff_conduct'
    | 'prescription'
    | 'no_show'
    | 'payment'
    | 'refund'
    | 'technical'
    | 'privacy'
    | 'other';

/** A visit that can be named. `at` is null for one without a fixed time. */
export type ComplaintVisit = {
    id: string;
    at: string | null;
    doctor: string | null;
    person: string | null;
};

export type OwnComplaintState = 'received' | 'in_review' | 'closed';

export type OwnComplaintRow = {
    id: string;
    number: string;
    topic: ComplaintTopic;
    state: OwnComplaintState;
    createdAt: string;
    /** By when our answer is out. Null: it is out. */
    dueAt: string | null;
    url: string;
};

/** `shared/complaints/patient-list` and `shared/complaints/console-list` (PA-101). */
export type OwnComplaintsPage = {
    list: Paginated<OwnComplaintRow>;
    topics: ComplaintTopic[];
    /** The newest own ones. */
    visits: ComplaintVisit[];
    hours: { from: string; to: string };
    isOpen: boolean;
    phone: string | null;
    help: { number: string; helplines: HelpLine[] };
    /** POST { topic, body, clinical, visit } with an Idempotency-Key. */
    fileUrl: string;
};

export type OwnComplaintLine = {
    id: string;
    isOurs: boolean;
    body: string | null;
    at: string;
    step: 'received' | 'answered' | 'accepted' | 'ended' | 'reopened' | null;
};

/** `shared/complaints/patient-one` and `shared/complaints/console-one`. */
export type OwnComplaintPage = {
    complaint: {
        id: string;
        number: string;
        topic: ComplaintTopic;
        state: OwnComplaintState;
        createdAt: string;
        dueAt: string | null;
        /** Null: somebody else wrote it for this person. */
        words: string | null;
        lines: OwnComplaintLine[];
        /** No: the right to act for the person has ended, so our answers are not here. */
        readsAnswers: boolean;
        canWrite: boolean;
        canAccept: boolean;
        /** "Not solved" can be said until then. Null: not now. */
        reopenUntil: string | null;
        /** It never means that somebody was told. */
        isDanger: boolean;
    };
    hours: { from: string; to: string };
    isOpen: boolean;
    phone: string | null;
    help: { number: string; helplines: HelpLine[] };
    /** POST with an Idempotency-Key: `write` and `reopen` take { body }. */
    urls: { write: string; accept: string; reopen: string };
    listUrl: string;
};

export type ComplaintState =
    | 'open'
    | 'acknowledged'
    | 'investigating'
    | 'escalated'
    | 'resolved'
    | 'closed';

export type ComplaintRow = {
    id: string;
    number: string;
    topic: ComplaintTopic;
    state: ComplaintState;
    isClinical: boolean;
    isUrgent: boolean;
    createdAt: string;
    dueAt: string;
    isLate: boolean;
    handledBy: string | null;
    /** Null: this reader may not read its words. */
    url: string | null;
};

/** `admin/complaints/list` (AD-19) and `console/shift-complaints/list`. */
export type ComplaintsPage = {
    list: Paginated<ComplaintRow>;
    /** Danger words that nobody has looked at. */
    urgent: ComplaintRow[];
    /** GET `?year=2027`: the file without names. Null in the console. */
    fileUrl: string | null;
};

export type ComplaintLine = {
    id: string;
    at: string;
    by: string | null;
    isFromPerson: boolean;
    /** The person reads this line. */
    isForPerson: boolean;
    /** The state it went into. Null: it stayed. */
    state: ComplaintState | null;
    changed: string[];
    note: string | null;
};

export type ComplaintQuestion = {
    id: string;
    question: string;
    namesVisit: boolean;
    askedBy: string | null;
    askedAt: string;
    answerBy: string;
    answer: string | null;
    answeredAt: string | null;
};

/** `admin/complaints/one` and `console/shift-complaints/one`. Each opening is one line in the access log. */
export type ComplaintPage = {
    complaint: {
        id: string;
        number: string;
        topic: ComplaintTopic;
        state: ComplaintState;
        isClinical: boolean;
        words: string | null;
        answer: string | null;
        name: string | null;
        who: 'patient' | 'doctor' | 'staff' | 'contact_page' | null;
        /** Masked; the whole number comes from `urls.number`. */
        phone: string | null;
        email: string | null;
        createdAt: string;
        dueAt: string;
        isLate: boolean;
        resolvedAt: string | null;
        reopened: number;
        /** The unseen danger word on this page. It goes back as `urgent_at` with `seen`, `reply` and `resolve`. */
        urgentAt: string | null;
        seenBy: string | null;
        handledBy: string | null;
        isMine: boolean;
        doctor: {
            name: string;
            /** For admins alone. */
            complaints: number | null;
            /** With how many people the doctor spoke that day: with one or two they can guess who asks. */
            peopleThatDay: number | null;
            isHeard: boolean;
        } | null;
        colleague: { id: string; name: string | null } | null;
        visitAt: string | null;
        hasVisit: boolean;
        refundUrl: string | null;
        lines: ComplaintLine[];
        questions: ComplaintQuestion[];
        colleagues: { id: string; name: string }[];
        may: {
            take: boolean;
            unmark: boolean;
            nameVisit: boolean;
            addVisit: boolean;
            ask: boolean;
        };
    };
    topics: ComplaintTopic[];
    /** The visit of `?visit=NUMBER`. False: there is none for this person. Null: nobody asked. */
    visitFound: ComplaintVisit | false | null;
    askDays: number;
    /** What `escalate` takes with its note: { note, kind, severity }. */
    incident: { kinds: string[]; severities: string[]; wordsMin: number };
    /** WP-16b: the door to the recording of the call, for whoever handles the case. Null: there is none. */
    recording: {
        open: string;
        close: string;
        hasPicture: boolean;
        stepUp: { url: string; method: 'pin' | 'totp'; minutes: number };
    } | null;
    /** WP-20: what the AI wrote about the consult. Null: this reader may not open it with this case. */
    aidsUrl: string | null;
    /** All by POST but `self`; `note`, `reply`, `ask`, `resolve` and `escalate` with an Idempotency-Key. `number` answers JSON { phone }. */
    urls: {
        self: string;
        take: string;
        seen: string;
        note: string;
        topic: string;
        visit: string;
        reply: string;
        clinical: string;
        ask: string;
        resolve: string;
        escalate: string;
        number: string;
    };
    listUrl: string;
};

export type QuestionRow = {
    id: string;
    askedAt: string;
    answerBy: string;
    answeredAt: string | null;
    isLate: boolean;
};

/** `console/questions/index`: our questions to the doctor of this login. Nothing says that there is a complaint. */
export type QuestionsPage = {
    list: Paginated<QuestionRow>;
    questionsUrl: string;
};

/** `console/questions/one`. */
export type QuestionPage = {
    question: {
        id: string;
        askedAt: string;
        answerBy: string;
        answeredAt: string | null;
        isLate: boolean;
        question: string;
        answer: string | null;
        visitAt: string | null;
    };
    /** POST { answer } with an Idempotency-Key, once. */
    answerUrl: string;
    listUrl: string;
};
