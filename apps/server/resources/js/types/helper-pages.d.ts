import type { HelpNow } from './booking-pages';

// The helper of the patients (plan-WP-21). "Who" is always the one login that wrote the talk, while it may act for the person.
//
// - Every address answers JSON and nothing of it may be kept.
// - Errors are problem+json with `code` = the word of `helper_errors`, and each carries `emergencyNumber`.

/** A fee that is still open for what was sent. Null: nothing is open. The helper and the page of the case get the same one. */
export type OpenFee = {
    taka: number;
    payBy: string | null;
    payUrl: string;
} | null;

/** The levels of a talk. It only rises. */
export type HelperLevel = 'normal' | 'beyond_normal' | 'danger';

export type HelperLine = {
    /** Why: to ask for what stands before it. */
    id: string;
    /** Why: on which side it stands; everything else is "AI helper, not a doctor". */
    isMe: boolean;
    /** Why: how it is shown and which buttons stand below it. */
    kind:
        | 'question'
        | 'topic'
        | 'doctor_kind'
        | 'medicine'
        | 'which_medicine'
        | 'value'
        | 'sent'
        | 'beyond_normal'
        | 'danger'
        | 'refused';
    /** Why: the words in the language of the person. Of what was sent: what is true now, not with a doctor yet, or gone. */
    text: string;
    /** Why: which buttons help after a no. */
    refusedFor:
        | 'switch_off'
        | 'dose_change'
        | 'diagnosis_request'
        | 'out_of_scope'
        | 'not_own_medicine'
        | 'not_own_value'
        | 'better_doctor'
        | 'no_approved_text'
        | 'unsafe_reply'
        | null;
    /** Why: the heading of an approved text. */
    topic: { titleBn: string; titleEn: string } | null;
    /** Why: a medicine may have several contents, each with its own text: this is the one the text is about. */
    content: string | null;
    /** Why: opens the list of doctors with this kind. Never one doctor. */
    doctorKind: { slug: string; nameBn: string; nameEn: string } | null;
    /** Why: the time beside it. */
    sentAt: string;
};

export type HelperTalk = {
    /** Why: names the talk in every address and in the live line. */
    id: string;
    /** Why: whom it is about. */
    personId: string;
    /** Why: from `danger` on the warning stands above everything. */
    level: HelperLevel;
    /** Why: a closed talk is only read. */
    isOpen: boolean;
    /** Why: a question still waits for its answer. */
    isWaiting: boolean;
    /** Why: at most 50, the oldest first. */
    lines: HelperLine[];
    /** Why: there are older ones. */
    hasMore: boolean;
    /** Why: the button "send to a doctor on duty". `chatId`: the newest case of this talk, to open it; none that nobody paid. */
    doctor: {
        canSend: boolean;
        isOnDuty: boolean;
        /** Why: said before it is sent. 0: free, as a danger always is. */
        feeTaka: number;
        chatId: string | null;
        /** Why: no doctor sees that case before it is paid. */
        fee: OpenFee;
    };
    /** Why: 999, helplines, hospitals. Only at the level `danger`. */
    help: HelpNow | null;
};

/** The answer to a line that was sent. */
export type HelperSent = {
    /** Why: the talk in which the line stands now, it may be another one. Null: it warned, and nothing could be read. */
    talk: HelperTalk | null;
    /** Why: the warning goes on the screen at once. */
    isDanger: boolean;
    /** Why: false: it warned and was not stored. */
    isKept: boolean;
};

/** What was sent to a doctor on duty and the answer. */
export type DoctorAnswer = {
    /** Why: names the case in the address of older lines. */
    id: string;
    /** Why: `late` says "not answered yet, you can book". No time is promised before. */
    state:
        | 'unpaid'
        | 'unpaid_ended'
        | 'waiting'
        | 'late'
        | 'answered'
        | 'closed';
    /** Why: no doctor sees it before it is paid. */
    fee: OpenFee;
    /** Why: late and paid: the way to ask for the money. Null `paymentUrl`: somebody else paid. Null: no money is with us. */
    paid: { taka: number; paymentUrl: string | null; isAsked: boolean } | null;
    /** Why: at most 50, the oldest first. */
    lines: {
        id: string;
        isDoctor: boolean;
        text: string | null;
        /** Why: name and BMDC number (BMDC 7.4). */
        doctor: string | null;
        at: string;
    }[];
    /** Why: there are older ones. */
    hasMore: boolean;
    /** Why: the way back to the helper. */
    isFromHelper: boolean;
};

/** component `patient/doctor-chats/show` */
export type DoctorAnswerPage = {
    /** Why: the bar "acting for". Null: the own case. */
    barName: string | null;
    person: { name: string };
    chat: DoctorAnswer;
    /** Why: "book this doctor" is a visit for this person. */
    bookUrl: string;
    helperUrl: string;
};

/** component `patient/helper/index` */
export type HelperPage = {
    /** Why: the bar "acting for". Null: the own talk. */
    barName: string | null;
    /** Why: whom it is about stands in every heading. */
    person: { id: string; name: string };
    /** Why: false: no list of danger words is published, so nobody could be warned. */
    isOpen: boolean;
    /** Why: what the helper is and what it is not, written by our medical lead. */
    rule: { bn: string; en: string };
    /** Why: the buttons of the approved texts. */
    topics: { code: string; titleBn: string; titleEn: string }[];
    /** Why: the buttons "what is it for". */
    medicines: { id: string; name: string }[];
    /** Why: the buttons "read this value out", the newest of each kind. Empty while the switch is off. */
    values: { id: string; nameBn: string; nameEn: string; at: string }[];
    /** Why: how long one line may be. */
    longest: number;
    /** Why: the talk that is open. */
    talk: HelperTalk | null;
    talksUrl: string;
    emergencyUrl: string;
    doctorsUrl: string;
};
