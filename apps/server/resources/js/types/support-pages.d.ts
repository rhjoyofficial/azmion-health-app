// The props contracts of support (plan-WP-15, 15b), read by the tests of the controllers through SupportPagesContract. A time is ISO
// 8601 in UTC. What a reader may not see is null, never an empty text.
import type { Paginated } from '@/kit/data/list-query';
import type { HelpLine } from './booking-pages';
import type {
    ComplaintPage,
    ComplaintTopic,
    ComplaintsPage,
    OwnComplaintPage,
    OwnComplaintsPage,
    QuestionPage,
    QuestionsPage,
} from './complaint-pages';

export type SupportLine = {
    id: string;
    isOurs: boolean;
    body: string;
    at: string;
    /** Who of our people wrote it. Always null on the page of the person: they read only "Support". */
    by: string | null;
};

/** `shared/support/patient` and `shared/support/console`: the login itself, nobody else. */
export type SupportPage = {
    /** Every day in Dhaka, "09:00". */
    hours: { from: string; to: string };
    isOpen: boolean;
    /** Our number, when the office has set one. */
    phone: string | null;
    help: { number: string; helplines: HelpLine[] };
    chat: {
        isClosed: boolean;
        lines: SupportLine[];
        /** The oldest line shown, for `?before=`. Null: there is nothing older. */
        before: string | null;
    } | null;
    /** The newest wish for a call. Not open: called, or nobody was reached. */
    callBack: { at: string; isOpen: boolean } | null;
    /** When we can call: today, tomorrow and the day after, inside our hours. */
    callTimes: { from: string; to: string }[];
    /** A danger word stands in what this login wrote and the conversation is open. It never means that somebody was told. */
    isDanger: boolean;
    /** POST { body } with an Idempotency-Key. */
    writeUrl: string;
    /** POST { at, note } with an Idempotency-Key. */
    callUrl: string;
};

/** What stands above every field a person can write to us in (decision 22), before the first letter. */
export type NotAnEmergencyService = Pick<
    SupportPage,
    'hours' | 'isOpen' | 'phone' | 'help'
>;

export type SupportThreadState = 'waiting' | 'answered' | 'closed';

export type SupportThreadRow = {
    id: string;
    kind: 'chat' | 'call_back';
    name: string | null;
    state: SupportThreadState;
    lastAt: string;
    callAt: string | null;
    isUrgent: boolean;
    handledBy: string | null;
    /** Null: their own side, a colleague does it. */
    url: string | null;
};

/** `admin/support/index` (AD-17). The words stand only on the page of one conversation. */
export type SupportInboxPage = {
    list: Paginated<SupportThreadRow>;
    /** Danger words nobody has looked at, oldest first, whatever the list shows. */
    urgent: SupportThreadRow[];
    /** No phone is on the list of decision 34. */
    wakesNobody: boolean;
    /** Null: this reader may not change the list. */
    phonesUrl: string | null;
};

/** `admin/support/thread`. Each opening is one line in the access log. */
export type SupportThreadPage = {
    thread: {
        id: string;
        kind: 'chat' | 'call_back';
        name: string | null;
        who: string;
        /** Masked; the whole number comes from `urls.number`. */
        phone: string | null;
        state: SupportThreadState;
        /** Open for the danger word only: no answer, no taking, no end. */
        isOwnSide: boolean;
        isUrgent: boolean;
        /** The unseen danger word on this page. It goes back as `urgent_at` with `seen` and `write`. Null: this page shows none. */
        urgentAt: string | null;
        /** When it stands on another page: `?before=` for that one, null for the newest. */
        urgentBefore: string | null;
        seenBy: string | null;
        handledBy: string | null;
        callAt: string | null;
        /** Of the task of a call-back. */
        taskState: SupportTaskState | null;
        createdAt: string;
        lines: SupportLine[];
        before: string | null;
    };
    /** `write` takes { body, urgent_at } with an Idempotency-Key, `seen` { urgent_at }. `number` answers JSON { phone }. All by POST. */
    urls: {
        take: string;
        write: string;
        close: string;
        seen: string;
        number: string;
    };
    listUrl: string;
};

export type SupportTaskState =
    | 'open'
    | 'in_progress'
    | 'done'
    | 'unreachable'
    | 'cancelled';

export type SupportTaskRow = {
    id: string;
    kind: string;
    state: SupportTaskState;
    dueAt: string;
    isLate: boolean;
    name: string | null;
    /** Masked, and only while the task is open; the whole one is POST `{tasksUrl}/{id}/number`, JSON { phone }. */
    phone: string | null;
    isForPerson: boolean;
    tries: number;
    /** What our people wrote about each try. */
    note: string | null;
    handledBy: string | null;
    isMine: boolean;
    endedBy: string | null;
    endedAt: string | null;
    caseUrl: string | null;
    /** A call-back of their own side: a colleague does it, and number and words are null. */
    isOwnSide: boolean;
    /** Of their own side, and nobody else works who may call: they may do it. */
    isNobodyElse: boolean;
    bookingUrl: string | null;
};

/** `admin/support/tasks` (AD-18). POST `{tasksUrl}/{id}/take`, `{tasksUrl}/{id}/outcome` { reached, note }. */
export type SupportTasksPage = {
    list: Paginated<SupportTaskRow>;
    tasksUrl: string;
};

/** `admin/support/alarm-phones` (decision 34): admins with a fresh second step. */
export type AlarmPhonesPage = {
    phones: {
        place: number;
        name: string;
        /** Masked; it goes back with DELETE `{phonesUrl}/{place}`. */
        phone: string;
        isLoginClosed: boolean;
    }[];
    most: number;
    /** A code was sent to this number and waits to be typed: POST `{phonesUrl}/confirm` { code }. */
    waiting: { name: string; phone: string } | null;
    /** POST { name, phone } sends the code. */
    phonesUrl: string;
};

/** Every page of support and complaints by its component, for SupportPagesContract. */
// ---------------------------------------------------------------- The contact page for our people (plan-WP-15 decision 32)

export type ContactTopic =
    | 'question'
    | 'complaint'
    | 'shown_in_video'
    | 'my_data'
    | 'other';

export type ContactState = 'open' | 'in_progress' | 'done' | 'spam';

/** No words and no name. Without `url` this reader may not open it: then it is only told that it waits. */
export type ContactRow = {
    id: string;
    number: string;
    topic: ContactTopic;
    state: ContactState;
    isUrgent: boolean;
    createdAt: string;
    dueAt: string;
    isLate: boolean;
    handledBy: string | null;
    url: string | null;
};

/** component `admin/support/contact`. */
export type ContactListPage = {
    list: Paginated<ContactRow>;
    urgent: ContactRow[];
    videos: ContactRow[];
    topics: ContactTopic[];
};

export type ContactCase = {
    id: string;
    number: string;
    topic: ContactTopic;
    state: ContactState;
    words: string;
    language: 'bn' | 'en';
    name: string;
    phone: string | null;
    email: string | null;
    createdAt: string;
    dueAt: string;
    isLate: boolean;
    /** The danger word that nobody has looked at, by its time; it goes back with "seen". */
    urgentAt: string | null;
    seenBy: string | null;
    handledBy: string | null;
    isMine: boolean;
    isHandedOver: boolean;
    outcome: string | null;
    endedBy: string | null;
    endedAt: string | null;
    video: { title: string; url: string | null } | null;
    complaint: { number: string; url: string | null } | null;
    may: {
        take: boolean;
        handOver: boolean;
        done: boolean;
        complaint: boolean;
        spam: boolean;
    };
};

/** component `admin/support/contact-message`. */
export type ContactMessagePage = {
    message: ContactCase;
    topics: ComplaintTopic[];
    colleagues: { id: string; name: string }[];
    /** Null: nobody has asked for a doctor yet. */
    doctors: { id: string; name: string; register: string }[] | null;
    urls: {
        take: string;
        seen: string;
        handOver: string;
        complaint: string;
        done: string;
        spam: string;
        number: string;
    };
    listUrl: string;
};

export type SupportPageComponents = {
    'admin/support/contact': ContactListPage;
    'admin/support/contact-message': ContactMessagePage;
    'shared/support/patient': SupportPage;
    'shared/support/console': SupportPage;
    'admin/support/index': SupportInboxPage;
    'admin/support/thread': SupportThreadPage;
    'admin/support/tasks': SupportTasksPage;
    'admin/support/alarm-phones': AlarmPhonesPage;
    'shared/complaints/patient-list': OwnComplaintsPage;
    'shared/complaints/console-list': OwnComplaintsPage;
    'shared/complaints/patient-one': OwnComplaintPage;
    'shared/complaints/console-one': OwnComplaintPage;
    'admin/complaints/list': ComplaintsPage;
    'admin/complaints/one': ComplaintPage;
    'console/shift-complaints/list': ComplaintsPage;
    'console/shift-complaints/one': ComplaintPage;
    'console/questions/index': QuestionsPage;
    'console/questions/one': QuestionPage;
};
