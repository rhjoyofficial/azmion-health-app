import type { IsoTime } from './admin-pages';
import type { AuthProblem, ConsentDocument } from './auth-pages';
import type {
    AccountConsentText,
    AreaChoices,
    FamilyName,
    Relationship,
} from './accounts-pages';
import type {
    BookingDoctorsPage,
    BookingFacts,
    BookingStartPage,
    BookingTimesPage,
    ConsentText,
    BookingEmergencyPage,
    IntakeQuestion,
} from './booking-pages';
import type { CallPage } from './calls-pages';
import type { PriceLine, WaitPage } from './payment-pages';

// The health worker beside a patient (plan-WP-24 decisions 20 to 22): the page of the worker and the page where the patient ends the help.
//
// - The number that was looked up is on neither page: the server keeps it in the login's own session.
// - "Not found" is one answer, whatever the reason.

/**
 * look: a number is asked for. found: somebody was found. code: the code was sent. pick: the code was right, for whom is it?
 * agree: somebody was typed in, the patient ticks and reads the code out. family: the number has an account, who is the person to its holder?
 */
export type HelpStep = 'look' | 'found' | 'code' | 'pick' | 'agree' | 'family';

/** What the worker typed. Why: the patient looks at it before they agree. */
export type TypedPerson = {
    name: string;
    birthDate: string;
    sex: 'female' | 'male' | 'other';
    upazilaId: string | null;
    preferredLanguage: 'bn' | 'en';
};

/** An own session that is over. The access is gone, so there is no name, only its first letters; null for somebody who is gone too. */
export type EndedHelp = {
    id: string;
    initials: string | null;
    startedAt: IsoTime;
    how: 'worker' | 'patient' | 'consult' | 'time' | 'newer';
};

export type HelpChoice = {
    id: string;
    /** Why: shown only after the patient has read the code out. */
    name: string;
    /** Why: the holder of the number stands first, the others are their children. */
    isHolder: boolean;
};

export type OpenHelp = {
    id: string;
    name: string;
    endsAt: IsoTime;
    /** The start page of the session. */
    url: string;
    /** POST. */
    endUrl: string;
};

export type HelpPageProps = {
    step: HelpStep;
    /** null: nothing was looked up, or too long ago. */
    lookup: { match: boolean; initials: string | null } | null;
    people: HelpChoice[];
    sessions: OpenHelp[];
    ended: {
        rows: EndedHelp[];
        newerUrl: string | null;
        olderUrl: string | null;
    };
    /** The lists for typing somebody in; null before a look-up, and for a reader who may not register. */
    form: {
        areas: AreaChoices;
        languages: ('bn' | 'en')[];
        ownAccountAge: number;
    } | null;
    /** Only in the step `agree`. The same for a number with an account and one without. The texts are in the language of the patient. */
    register: { person: TypedPerson; documents: ConsentDocument[] } | null;
    /** Only in the step `family`, so after the right code: the holder of the number. The declaration is null for a child. */
    family: {
        person: TypedPerson;
        holder: string;
        /** What the person can be to the holder, by the ages of the two. */
        relationships: Relationship[];
        declaration: AccountConsentText | null;
        /** The other adults of that family, who will see the person too. */
        seenBy: FamilyName[];
    } | null;
    problem: AuthProblem | null;
    codeMinutes: number;
    /** All POST. */
    actions: {
        lookUp: string;
        sendCode: string;
        checkCode: string;
        pick: string;
        startOver: string;
        register: string;
        sendRegisterCode: string;
        agree: string;
        family: string;
    };
};

export type AssistShowPageProps = {
    helper: string;
    /** The patient, when the reader manages the family; null on one's own page. */
    personName: string | null;
    startedAt: IsoTime;
    /** When it ends by itself, or when it ended. */
    endsAt: IsoTime;
    isOpen: boolean;
    /** POST; null when it is over. */
    endUrl: string | null;
};

/** The start page of a session: who sits there, and what was booked with help and is still to come. */
export type HelpHomePageProps = {
    patient: {
        name: string | null;
        age: number | null;
        sex: string | null;
    };
    endsAt: IsoTime;
    bookings: { id: string; url: string; facts: BookingFacts }[];
    bookUrl: string;
    /** POST. */
    endUrl: string;
};

/** One booking made with help. Nothing the patient has stored is in it, and no answer of the form. */
export type HelpBookingPageProps = {
    barName: string | null;
    booking: BookingFacts;
    /** Until when the time is held; null when nothing is to be paid. */
    payBy: IsoTime | null;
    serverNow: string;
    /** The questions, while nothing is written; the worker writes once and does not read it again. */
    form: { questions: IntakeQuestion[]; saveUrl: string } | null;
    isFormWritten: boolean;
    consent: {
        isGiven: boolean;
        /** In both languages, that of the patient first; empty when nobody can say yes now. */
        texts: ConsentText[];
        /** POST {version, shown_locale}: the code that the patient reads out as the yes. */
        codeUrl: string;
        /** POST {code}. */
        giveUrl: string;
    };
    /** The url (POST) is null while the bank is asked. */
    pay: {
        lines: PriceLine[];
        toPayTaka: number;
        url: string | null;
        checkedUntil: IsoTime | null;
        isPractice: boolean;
    } | null;
    callUrl: string | null;
    homeUrl: string;
    problem: AuthProblem | null;
    codeMinutes: number;
};

export type AssistPageComponents = {
    'admin/hw/index': HelpPageProps;
    'admin/hw/session': HelpHomePageProps;
    'admin/hw/booking': HelpBookingPageProps;
    'admin/hw/book-start': BookingStartPage;
    'admin/hw/book-doctors': BookingDoctorsPage;
    'admin/hw/book-times': BookingTimesPage;
    'admin/hw/emergency': BookingEmergencyPage;
    'admin/hw/wait': WaitPage;
    'admin/hw/call': CallPage;
    'patient/assist/show': AssistShowPageProps;
};
