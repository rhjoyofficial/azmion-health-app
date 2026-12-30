// The props of the prescription pages (plan-WP-17), and the JSON the writing page gets and sends. HEALTH DATA of one patient, for the
// doctor of the consult only (RxAccess: everybody else gets a 404). Rules the types follow:
// - Nothing says that something is hidden from this doctor (decision 17): no count, no gap, no hint.
// - Every address arrives as a prop; the page builds none.
// - Times are ISO 8601 from the server, a day is `YYYY-MM-DD`. An amount is a text ("0.5"), never a float.

import type { Paginated } from '@/kit/data/list-query';
import type { AccountStepUp } from '@/types/accounts-pages';

export type RxBoth = { bn: string; en: string };
export type RxContent = { id: string; name: string };

export type RxKind =
    | 'marks'
    | 'every_days'
    | 'weekly'
    | 'monthly'
    | 'every_hours'
    | 'as_needed'
    | 'once';
export type RxUnit =
    | 'tablet'
    | 'capsule'
    | 'ml'
    | 'drop'
    | 'puff'
    | 'sachet'
    | 'suppository'
    | 'unit'
    | 'application'
    | 'ampoule';
export type RxRoute =
    | 'oral'
    | 'topical'
    | 'inhaled'
    | 'injection'
    | 'eye'
    | 'ear'
    | 'nasal'
    | 'rectal'
    | 'other';
export type RxFood = 'before_food' | 'after_food' | 'with_food' | 'bedtime';

/** One medicine as the page keeps it. `sentence` comes from the server and is null until it has seen the line. */
export type RxLine = {
    key: string;
    medicineId: string | null;
    name: string;
    strength: string | null;
    contents: RxContent[];
    /** route and unit are null only while the doctor has not chosen; no line is saved like that. */
    route: RxRoute | null;
    kind: RxKind;
    unit: RxUnit | null;
    morning: string | null;
    noon: string | null;
    night: string | null;
    amount: string | null;
    maxPerDay: string | null;
    everyHours: number | null;
    stepDays: number | null;
    weekDays: number[] | null;
    monthDay: number | null;
    food: RxFood | null;
    foodMinutes: number | null;
    days: number | null;
    untilNextVisit: boolean;
    ownWords: string | null;
    ownWordsAgree: boolean;
    continuesKey: string | null;
    priorPaperId: string | null;
    priorPaperSeen: boolean;
    sentence: RxBoth | null;
};

export type RxTest = { name: string; note: string | null };

export type RxFacts = {
    allergies: {
        answer: 'none' | 'these' | 'could_not_ask' | null;
        said: string[];
    };
    pregnancy: 'yes' | 'no' | 'not_known' | null;
    weight: { kg: string | null; not_known: boolean; said_by: string | null };
    age_years: number | null;
};

/** `level`: stop = cannot be signed; serious = a reason in words; tick = read and ticked; quiet = nothing to do. */
export type RxFinding = {
    key: string;
    level: 'stop' | 'serious' | 'tick' | 'quiet';
    kind: string;
    lineKey: string | null;
    text: string;
    asks: 'in_person' | 'not_prescribed' | null;
    sayDoNotStop: boolean;
    answered: boolean;
    answer: string | null;
};

export type RxCheck = {
    findings: RxFinding[];
    pairs: number;
    contents: number;
    pregnancyRules: number;
    sampleRules: boolean;
};

export type RxDraft = {
    prescriptionId: string;
    number: string;
    versionNo: number;
    version: string;
    savedAt: string;
    changeReason: string | null;
    diagnosis: string | null;
    adviceBn: string | null;
    adviceEn: string | null;
    followUpAfterDays: number | null;
    facts: RxFacts;
    lines: RxLine[];
    tests: RxTest[];
    check: RxCheck;
    actions: RxOwnActions;
};

export type RxPatient = {
    name: string;
    age: number | null;
    sex: string | null;
    asked: { age: boolean; pregnancy: boolean; weight: boolean };
    allergies: {
        words: string;
        severity: string | null;
        saidBy: string;
        on: string;
        known: boolean;
    }[];
    running: { name: string; number: string }[];
    papers: RxPaper[];
};

/** Of the page. */
export type RxActions = {
    page: string;
    save: string;
    preview: string;
    allergy: string;
    close: string;
    search: string;
    back: string;
};

/** Of one prescription: they are there from the first saved word on. */
export type RxOwnActions = {
    sign: string;
    change: string;
    cancel: string;
    /** POST -> RxPrivateWarnings; null: there is none, or the days of reading are over. */
    privateWarnings: string | null;
};

/** About a medicine that the patient keeps private and has shown to the signing doctor alone. The signed record names none. */
export type RxPrivateWarnings = {
    warnings: {
        version: number;
        medicine: string;
        text: string;
        reason: string | null;
    }[];
};

/** An earlier prescription in the records of the patient that this doctor may open now. */
export type RxPaper = { id: string; title: string; on: string; url: string };

/** component `console/consults/prescription`: GET /console/consults/{consult}/prescription. */
export type RxWritingPage = {
    consult: {
        id: string;
        status: 'in_progress' | 'interrupted' | 'ended' | 'closed';
        mode: 'video' | 'audio';
        label: string;
        outcome: string | null;
        videoSeconds: number;
        endedAt: string | null;
        closedAt: string | null;
        closeKind: string | null;
        openPoints: string[];
    };
    patient: RxPatient;
    draft: RxDraft | null;
    refusal: string | null;
    signed: {
        prescriptionId: string;
        number: string;
        version: number;
        status: 'signed' | 'amended' | 'cancelled';
        signedAt: string;
        cancelledAt: string | null;
        actions: RxOwnActions;
    } | null;
    missingForSigning: string[];
    officePhone: string;
    /** Of a change, a cancel and an end without a prescription. */
    reasonMinChars: number;
    choices: { units: RxUnit[]; kinds: RxKind[] };
    actions: RxActions;
    /** For a login that is too old to sign. */
    ownStepUp: AccountStepUp | null;
};

export type RxPicture = {
    picture: string;
    amount?: string;
    step?: number;
    days?: number[];
    day?: number;
    hours?: number;
    when?: string;
    minutes?: number;
};

export type RxWordsLine = {
    name: string;
    contents: { name: string; strength: string | null }[];
    strength: string | null;
    route: string;
    typed: boolean;
    continues: boolean;
    pictures: RxPicture[];
    sentenceBn: string;
    sentenceEn: string;
    ownWords: string | null;
};

/** The answer of the preview: the words exactly as they will be signed. */
export type RxPreview = {
    wordsHash: string;
    missingFacts: string[];
    check: RxCheck;
    words: {
        number: string;
        version: number;
        date: string;
        label: string;
        patient: {
            name: string;
            /** As signed: "34 years", "8 months"; empty when nobody knows it. */
            age: string;
            sex: string | null;
            weightKg: string | null;
        };
        doctor: {
            nameBn: string | null;
            nameEn: string;
            degrees: string | null;
            bmdcNumber: string;
        };
        diagnosis: string;
        lines: RxWordsLine[];
        tests: RxTest[];
        adviceBn: string | null;
        adviceEn: string | null;
        followUpOn: string | null;
    };
};

export type RxMedicineHit = {
    id: string;
    name: string;
    contents: RxContent[];
    strength: string | null;
    form: string;
    maker: string | null;
    never: boolean;
    looksLike: string[];
};

export type RxSearchAnswer = {
    medicines: RxMedicineHit[];
    contents: (RxContent & { never: boolean })[];
};

/** The contents of medicines, for the office (admin/contents). Names of contents, no patient. */
export type RxContentRow = RxContent & {
    otherNames: string[];
    groups: string[];
    neverRemote: boolean;
    /** Where the "never" stands. */
    source: string | null;
    ofTheLaw: boolean;
    /** This page with the content opened: it tells what is forbidden along with it. */
    openUrl: string;
};

export type RxQuestionKind =
    | 'new_content'
    | 'other_name'
    | 'take_off'
    | 'group_add'
    | 'group_end';

export type RxContentQuestion = {
    id: string;
    kind: RxQuestionKind;
    name: string | null;
    content: string | null;
    group: string | null;
    holdsForbiddenName: boolean;
    reason: string;
    source: string;
    askedBy: string | null;
    askedAt: string;
    mine: boolean;
    answerUrl: string;
};

export type RxSigningWaitsFor =
    | 'switched_off'
    | 'sample_medicines'
    | 'rules_not_real'
    | 'no_names_of_the_law'
    | 'open_questions'
    | 'no_seal_key'
    | 'patient_side_missing';

export type RxContentsPageProps = {
    contents: Paginated<RxContentRow>;
    questions: RxContentQuestion[];
    moreQuestions: boolean;
    /** What still keeps the doctors from signing on this website; empty when they can. */
    signingWaitsFor: RxSigningWaitsFor[];
    opened: (RxContent & { goesAlong: string[]; forbidUrl: string }) | null;
    actions: { ask: string };
};

/** The office reads a signed prescription (admin/prescriptions/show). The words come only with a written reason. */
export type RxOfficePageProps = {
    number: string;
    reasonMinChars: number;
    actions: {
        /** POST { reason } -> RxOfficeAnswer. */
        read: string;
        /** POST { reason } -> RxPrivateWarnings; null: there is none, or this is a supervisor. */
        privateWarnings: string | null;
        /** POST { reason } with an Idempotency-Key and a fresh second step; null without the right. */
        cancel: string | null;
    };
};

export type RxOfficeVersion = {
    status: 'signed' | 'superseded' | 'cancelled';
    signedAt: string;
    changeReason: string | null;
    cancelledAt: string | null;
    cancelReason: string | null;
    words: RxPreview['words'];
    /** Never for the patient's side: what was asked and what the checker said. */
    record: {
        facts: {
            allergies: { answer: string | null; said: string[] };
            pregnancy: string | null;
            weight: { kg: string | null; not_known: boolean };
        };
        answers: Record<string, string>;
        warnings: {
            code: string;
            line: string | null;
            text: string;
            reason: string | null;
        }[];
    };
};

export type RxOfficeAnswer = { versions: RxOfficeVersion[] };

/** The own signed paper after the days of reading (console/consults/own-paper): to stop it, and nothing else of the patient. */
export type RxOwnPaperProps = {
    signed: NonNullable<RxWritingPage['signed']>;
    words: RxPreview['words'];
    reasonMinChars: number;
};
