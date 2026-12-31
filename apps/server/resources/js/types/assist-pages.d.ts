import type { IsoTime } from './admin-pages';
import type { AuthProblem } from './auth-pages';

// The health worker beside a patient (plan-WP-24 decisions 20 to 22): the page of the worker and the page where the patient ends the help.
//
// - The number that was looked up is on neither page: the server keeps it in the login's own session.
// - "Not found" is one answer, whatever the reason.

/** look: a number is asked for. found: somebody was found. code: the code was sent. pick: the code was right, for whom is it? */
export type HelpStep = 'look' | 'found' | 'code' | 'pick';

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
    problem: AuthProblem | null;
    codeMinutes: number;
    /** All POST. */
    actions: {
        lookUp: string;
        sendCode: string;
        checkCode: string;
        pick: string;
        startOver: string;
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
