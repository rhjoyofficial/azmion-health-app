import type { IsoTime } from './admin-pages';
import type { AuthProblem, ConsentDocument } from './auth-pages';
import type { AccountConsentText, AreaChoices } from './accounts-pages';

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
        declaration: AccountConsentText | null;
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

export type AssistPageComponents = {
    'admin/hw/index': HelpPageProps;
    'patient/assist/show': AssistShowPageProps;
};
