// The contract of the doctor's working place (plan-WP-19): what the server gives the workspace of a consult and its parts. HEALTH DATA:
// nothing of it goes into a title, an address, a log or the memory of the browser.
import type { AccountStepUp } from './accounts-pages';
import type { AuthProblem } from './auth-pages';
import type {
    ConsoleBookingRow,
    IntakeAnswer,
    IntakeQuestion,
    VoiceNote,
} from './booking-pages';
import type { CallPage, CallStatus } from './calls-pages';
import type {
    RxFood,
    RxLine,
    RxMedicineHit,
    RxPreview,
    RxTest,
    RxWritingPage,
} from './prescriptions-pages';
import type { SignedPage, VaultItemKind } from './vault-pages';

export type WorkConsult = {
    id: string;
    status: CallStatus;
    mode: CallPage['consult']['mode'];
    label: string;
    /** The office closed it: its notes stay unsigned. */
    closedForDoctor: boolean;
    /** Age and sex only when the record is open to this doctor (after a pass: not before the consent). */
    patient: { name: string | null; age: number | null; sex: string | null };
    reasonMinChars: number;
    /** Null: this doctor can not send the patient on now. */
    referral: WorkReferral | null;
    urls: {
        /** Null: the record is not open now. */
        history: string | null;
        /** The question of an emergency access; null while the record is open, or when this is no patient of the shift. */
        emergency: string | null;
        /** The form "something went wrong", about this consult. */
        incident: string | null;
        notes: string;
        correct: string;
        back: string;
        templates: string;
        favourites: string;
        /** Null: this doctor sees no proposals of the AI here. */
        ai: string | null;
    };
};

export type WorkAiKind = 'soap' | 'prescription' | 'care_plan';

export type WorkAiSpeaker = 'doctor' | 'patient' | 'other';

/** What the AI heard of a medicine. Every value stands in a line that was said; what does not is null and named in `unclear`. */
export type WorkAiMedicine = {
    heardName: string;
    strength: string | null;
    dose: string | null;
    times: string | null;
    days: number | null;
    /** The name stands in a line of the doctor. */
    byDoctor: boolean;
    unclear: ('strength' | 'dose' | 'times' | 'days')[];
    /** What the checker says of it. */
    says: { bn: string; en: string }[];
    /** Null: not on our list, several of this name, or never written after a call. */
    hit: RxMedicineHit | null;
};

/** One line the AI proposes. Nothing of it is in the note or the prescription before the doctor takes it. */
export type WorkAiItem = {
    id: string;
    version: string;
    section:
        | 'subjective'
        | 'objective'
        | 'assessment'
        | 'plan'
        | 'rx_item'
        | 'test'
        | 'advice'
        | 'follow_up'
        /** The doctor may have said not to take it. */
        | 'not_to_take';
    /** `[?]` stands for a value that was not heard clearly. */
    text: string;
    sure: 'high' | 'medium' | 'low';
    flags: (
        | 'no_source'
        | 'not_in_list'
        | 'not_allowed'
        | 'warning'
        | 'missing_part'
    )[];
    decision: 'kept' | 'edited' | 'removed' | null;
    medicine: WorkAiMedicine | null;
    lines: { speaker: WorkAiSpeaker; atMs: number; text: string }[];
};

export type WorkAiDraft = {
    /** Goes with the save of what was taken from it. */
    id: string | null;
    state: 'none' | 'writing' | 'ready' | 'failed' | 'unavailable';
    againLeft: number;
    items: WorkAiItem[];
};

/** The answer of `urls.ai`. */
export type WorkAi = {
    /** Why there is nothing; `ready`: the drafts say it themselves. */
    state:
        | 'ready'
        | 'running'
        | 'hearing'
        | 'silent'
        | 'not_recorded'
        | 'off'
        | 'unavailable';
    practice: boolean;
    mayDecide: boolean;
    missingMinutes: number | null;
    notHeard: ('allergies' | 'medicines_now' | 'pregnancy' | 'follow_up')[];
    drafts: Record<WorkAiKind, WorkAiDraft>;
    urls: { transcript: string; recording: string };
};

/** The text of the call, a hundred lines at a time. */
export type WorkTalk = {
    practice: boolean;
    data: {
        id: string;
        speaker: WorkAiSpeaker;
        atMs: number;
        text: string;
    }[];
    nextCursor: string | null;
};

export type WorkReferralKind = 'referral' | 'second_opinion';

/** DC-28: what the doctor may ask the patient after the call. */
export type WorkReferral = {
    url: string;
    /** Without those that still wait. */
    kinds: WorkReferralKind[];
    validDays: number;
    reasonMin: number;
    reasonMax: number;
};

export type WorkReferralDoctor = {
    id: string;
    name: string;
    line: string | null;
    specialities: string[];
};

export type WorkReferralTargets = {
    specialities: { id: string; name: string }[];
    doctors: WorkList<WorkReferralDoctor>;
};

export type WorkNoteWords = {
    subjective: string;
    objective: string;
    assessment: string;
    plan: string;
};

export type WorkNoteVersion = WorkNoteWords & {
    versionNo: number | null;
    signedAt: string | null;
    closedUnsignedAt: string | null;
    /** Why it was corrected. */
    reason: string | null;
};

/** The notes as they stand: the answer of every address of the notes. */
export type WorkNotes = WorkNoteVersion & {
    /** Goes with every write; null: there is no note yet. */
    version: string | null;
    savedAt: string | null;
    mayWrite: boolean;
    mayCorrect: boolean;
    /** The newest first. */
    older: WorkNoteVersion[];
};

export type WorkPage = {
    consult: WorkConsult;
    /** Null: closed, or this doctor may not call now. */
    call: CallPage | null;
    /** Null before the two have talked. */
    writing: RxWritingPage | null;
    notes: WorkNotes | null;
};

export type WorkList<T> = { data: T[]; nextCursor: string | null };

export type WorkOldPrescription = {
    id: string;
    number: string;
    on: string;
    doctor: string | null;
    diagnosis: string | null;
    medicines: string[];
};

export type WorkOldNote = WorkNoteWords & {
    id: string;
    on: string | null;
    doctor: string | null;
};

export type WorkPaper = {
    id: string;
    kind: VaultItemKind;
    title: string;
    on: string;
};

/** The part "patient". What the person hides is not there, and nothing says so. */
export type WorkHistory = {
    profile: {
        name: string;
        age: number | null;
        sex: string;
        bloodGroup: string | null;
        allergies: {
            words: string;
            severity: string | null;
            reaction: string | null;
        }[];
        conditions: { words: string; since: string | null; status: string }[];
    };
    /** Not there in an emergency: the form belongs to the doctor of the booking. */
    form?: {
        questions: IntakeQuestion[];
        answers: IntakeAnswer[];
        voice: VoiceNote | null;
    };
    running: { name: string; number: string }[];
    prescriptions: WorkList<WorkOldPrescription>;
    notes: WorkList<WorkOldNote>;
    papers: WorkList<WorkPaper>;
};

export type WorkOpenedPrescription = {
    number: string;
    words: RxPreview['words'];
};

export type WorkOpenedPaper = Omit<WorkPaper, 'id'> & {
    pages: SignedPage[];
    linkMinutes: number;
};

/** One patient of today: a row of the list of the day and where the consult stands. */
export type WorkDayRow = ConsoleBookingRow & {
    /** Null: paid, but the consult is not made yet. */
    consultStatus: CallStatus | 'cancelled' | 'pending_payment' | null;
    workUrl: string | null;
};

export type WorkDay = {
    serverNow: string;
    /** The day in Dhaka, "2026-12-30". */
    day: string;
    doctorId: string;
    isApproved: boolean;
    today: { rows: WorkDayRow[]; hasMore: boolean };
    /** The call is over and nobody has ended the consult. The oldest first. */
    unsigned: {
        rows: {
            patientName: string | null;
            endedAt: string;
            workUrl: string;
        }[];
        hasMore: boolean;
    };
    /** Null: not on a shift now. */
    duty: { endsAt: string; switch: string; url: string } | null;
    /** Chats of this doctor without an answer, and on a shift those that nobody has. */
    chats: number;
};

export type WorkTemplateKind = 'prescription' | 'advice' | 'test_set' | 'note';

export type WorkTemplate = {
    id: string;
    kind: WorkTemplateKind;
    name: string;
    uses: number;
};

export type WorkFavourite = {
    id: string;
    name: string;
    /** Null: it has left the list, or is not written by telemedicine. */
    medicine: RxMedicineHit | null;
    /** "1-0-1" */
    marks: string | null;
    food: RxFood | null;
    foodMinutes: number | null;
    days: number | null;
    ownWords: string | null;
};

/** GET /console/templates/mine */
export type WorkShelf = {
    templates: WorkTemplate[];
    favourites: WorkFavourite[];
};

/** POST /console/templates/{id}/take: with the names and contents of today. */
export type WorkTakenTemplate = {
    kind: WorkTemplateKind;
    lines: RxLine[];
    /** Names of medicines that nobody may take any more. */
    gone: string[];
    adviceBn: string | null;
    adviceEn: string | null;
    followUpAfterDays: number | null;
    tests: RxTest[];
    note: WorkNoteWords | null;
};

/** component `console/templates/index` */
export type WorkTemplatesPage = {
    shelf: WorkShelf;
    url: string;
    favouritesUrl: string;
};

type WorkChatTimes = {
    id: string;
    since: string;
    /** Until when the patient was promised an answer. */
    dueAt: string;
};

/** What nobody has yet: no name and no word, so that nobody picks. */
export type WorkWaitingChat = WorkChatTimes & {
    /** Null: a supervisor who takes no chats looks at it. */
    claimUrl: string | null;
};

export type WorkOwnChat = WorkChatTimes & {
    patientName: string | null;
    status: 'assigned' | 'answered';
    url: string;
};

export type WorkInbox = {
    serverNow: string;
    isOnShift: boolean;
    waiting: WorkWaitingChat[];
    mine: WorkOwnChat[];
    /** For the supervisor of the running shift: what the others hold. */
    ofShift: (WorkChatTimes & {
        doctorName: string | null;
        takeBackUrl: string;
    })[];
};

/** component `console/chats/index` */
export type WorkChatsPage = { inbox: WorkInbox; reasonMinChars: number };

export type WorkChat = WorkChatTimes & {
    status: 'assigned' | 'answered';
    /** Sent from the helper of the patients: how urgent it was. Null: from somewhere else. */
    helperLevel: 'normal' | 'beyond_normal' | 'danger' | null;
    patient: {
        name: string;
        age: number | null;
        sex: 'male' | 'female' | 'other' | null;
        allergies: string[];
    };
    lines: {
        id: string;
        side: 'patient' | 'doctor' | 'system';
        text: string | null;
        hasFile: boolean;
        doctor: string | null;
        at: string;
    }[];
    urls: {
        answer: string;
        giveBack: string | null;
        /** The question of an emergency access; null when it is not theirs to ask. */
        emergency: string | null;
        back: string;
    };
};

/** component `console/chats/show` */
export type WorkChatPage = { chat: WorkChat };

export type WorkNumbersSpan = {
    /** Null, as `noShows`: too small for this reader. */
    consults: number | null;
    /** Averages over the consults; null without one. */
    waitSeconds: number | null;
    lengthSeconds: number | null;
    noShows: number | null;
};

export type WorkNumbers = {
    /** The last 7 and 30 days, today with them. */
    spans: Record<'today' | 'week' | 'month', WorkNumbersSpan>;
    /** The number of the public. Null: patients give no stars. `average` null: the public sees none yet, it takes `fewest`. */
    stars: { average: number | null; fewest: number } | null;
    countedAt: string;
    /** For somebody who reads sums only: no number under this one is told. */
    hiddenUnder: number | null;
};

/** component `console/performance/index` */
export type WorkNumbersPage = { numbers: WorkNumbers };

/** component `admin/doctors/performance` */
export type AdminDoctorNumbersPage = {
    name: string;
    back: string;
    numbers: WorkNumbers;
};

/** component `console/office/unfinished` */
export type WorkUnfinishedPage = {
    rows: { doctorName: string | null; endedAt: string; closeUrl: string }[];
    reasonMinChars: number;
    ownStepUp: RxWritingPage['ownStepUp'];
};

/** component `console/emergency/ask` */
export type EmergencyAskPage = {
    place: 'consult' | 'queue_entry' | 'critical_alert' | 'doctor_chat';
    placeId: string;
    minutes: number;
    reasonMin: number;
    reasonMax: number;
    openUrl: string;
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
};

/** component `console/emergency/show` */
export type EmergencyShowPage = {
    /** Both by the clock of the server: the one of the phone may be wrong. */
    serverNow: string;
    expiresAt: string;
    historyUrl: string;
};
