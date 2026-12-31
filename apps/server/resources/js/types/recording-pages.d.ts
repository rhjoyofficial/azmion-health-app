// The props contract of the pages for recordings (plan-WP-16, 16b). Moments are ISO 8601 in UTC; an address is a prop or null, and a null
// means that the button is not shown. Who may watch is decided by the server at the page, at the press and for every MB.
import type { Paginated } from '@/kit/data/list-query';

/** "making" is asked again every few seconds with the same press. */
export type CopyState = 'none' | 'making' | 'ready' | 'failed';

/** One film for each person who was in the call; `offsetMs` is where it begins in the call. */
export type Film = {
    url: string;
    role: string;
    offsetMs: number;
    durationMs: number;
};

export type PlayAnswer = { copy: CopyState; films: Film[] };

export type RecordingStepUp = {
    url: string;
    method: 'pin' | 'totp';
    minutes: number;
};

export type RecordingPage = {
    consultId: string;
    startedAt: string | null;
    isWhole: boolean;
    gapSeconds: number;
    hasPicture: boolean;
    /** Null for the doctor: as long as the recording exists. */
    watchUntil: string | null;
    copy: CopyState;
    /** The last request of this person after the time was over. */
    request: { status: RequestStatus; askedAt: string } | null;
    stepUp: RecordingStepUp;
    urls: { play: string | null; close: string; request: string | null };
};

export type RequestStatus =
    | 'requested'
    | 'approved'
    | 'rejected'
    | 'delivered'
    | 'closed';

export type RecordingMode = 'off' | 'audio_only' | 'audio_video';

export type BothNames = { bn: string; en: string };

export type RecordingRuleRow = {
    ruleId: string;
    speciality: BothNames | null;
    kind: string | null;
    mode: RecordingMode;
    reason: string;
    setByName: string;
    setAt: string;
    isActive: boolean;
    endUrl: string | null;
};

export type RecordingRulesPage = {
    rules: Paginated<RecordingRuleRow>;
    default: RecordingMode;
    specialities: { id: string; name: BothNames }[];
    kinds: string[];
    actions: { set: string };
};

export type RecordingRequestRow = {
    requestId: string;
    /** A call of the reader's own side: nothing of it is shown and nothing can be done. */
    isOwn: boolean;
    patient: string;
    consultAt: string | null;
    reason: string;
    status: RequestStatus;
    askedAt: string;
    answer: string | null;
    decideUrl: string | null;
    deliverUrl: string | null;
};

export type RecordingRequestsPage = {
    requests: Paginated<RecordingRequestRow>;
};

export type QualityReviewRow = {
    reviewId: string;
    day: string;
    doctor: string;
    status: 'assigned' | 'done';
    points: number | null;
    url: string;
};

export type QualityReviewsPage = {
    reviews: Paginated<QualityReviewRow>;
    hasLeads: boolean;
    /** Open reviews that no medical lead may judge now. */
    withoutLead: number;
};

export type ReviewAnswer = 'no' | 'partly' | 'yes';

export type QualityReviewPage = {
    reviewId: string;
    day: string;
    doctor: string;
    startedAt: string | null;
    questions: string[];
    answers: Record<string, ReviewAnswer> | null;
    points: number | null;
    remark: string | null;
    isDone: boolean;
    urls: {
        save: string | null;
        open: string | null;
        close: string | null;
        /** WP-20: what the AI wrote about the consult. Null: this reader may not open it with this review. */
        aids: string | null;
        list: string;
    };
};

export type RecordingListPage = {
    recordings: Paginated<{
        consultId: string;
        doctor: string;
        startedAt: string | null;
        /** Null: the time is over. */
        watchUntil: string | null;
        url: string;
    }>;
};

export type OwnQualityPage = {
    reviews: Paginated<{
        reviewId: string;
        startedAt: string | null;
        points: number | null;
        answers: Record<string, ReviewAnswer> | null;
        remark: string | null;
    }>;
};

/** One emergency access that waits for its review (plan-WP-19 decision 23). The own one comes without the patient and the reason. */
export type EmergencyReviewRow = {
    accessId: string;
    isOwn: boolean;
    doctor: string;
    role: string;
    patient: string;
    place: string;
    reason: string;
    openedAt: string;
    expiresAt: string;
    isLate: boolean;
    /** How often each was opened, from the access log. */
    seen: { record: number; prescriptions: number; papers: number };
    /** Null while it is still open, and for the own one. */
    reviewUrl: string | null;
};

/** component `admin/emergency-access` */
export type EmergencyReviewsPage = {
    accesses: Paginated<EmergencyReviewRow>;
    severities: string[];
    noteMin: number;
    noteMax: number;
};

/** components `console/incidents/new` and `admin/incidents/new` (DC-20, plan-WP-19 decision 26). POST `saveUrl` { kind, severity, words, consult_id }. */
export type IncidentFormPage = {
    /** The consult it is about, when the writer came from one that is theirs to name. */
    consultId: string | null;
    kinds: string[];
    severities: string[];
    wordsMin: number;
    wordsMax: number;
    saveUrl: string;
};
