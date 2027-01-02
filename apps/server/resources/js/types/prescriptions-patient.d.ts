// The props of the prescription pages of the patient's side (plan-WP-17 decision 36). HEALTH DATA of one person. Rules the types follow:
// - Only the patient's part of the signed words: no fact, no warning, nobody who asked what.
// - Nothing says that something is hidden: a hidden prescription is not in the list, and its address is a 404.
// - Every address arrives as a prop; null means that this reader may not do it, or that it is not there yet.
import type { Paginated } from '@/kit/data/list-query';
import type { RxPreview, RxWordsLine } from '@/types/prescriptions-pages';

export type RxDrawing = {
    circles: { cx: string; cy: string; r: string }[];
    paths: string[];
};

/** One cell of the row of pictures; words and numbers are in the language of the page. */
export type RxCell = {
    picture: string;
    drawing: RxDrawing | null;
    label: string | null;
    value: string | null;
    boxes: { text: string; on: boolean }[];
};

export type RxTodayLine = {
    /** The place of the medicine in `words.lines`. */
    index: number;
    state: 'on' | 'not_today' | 'later' | 'when_needed' | 'over' | 'visit_due';
    begins: string | null;
    last: string | null;
    next: string | null;
};

export type RxPatientLine = RxWordsLine & {
    cells: RxCell[];
    /** "by mouth", "for the ear", in the language of the page. */
    routeText: string;
};

export type RxPatientRow = {
    id: string;
    number: string;
    date: string;
    status: 'valid' | 'cancelled';
    doctorNameBn: string | null;
    doctorNameEn: string;
    medicines: number;
    isRunning: boolean;
    url: string;
};

export type RxPatientListPage = {
    person: { name: string };
    barName: string | null;
    prescriptions: Paginated<RxPatientRow>;
};

/** The bell of one medicine; the own side alone gets any. */
export type RxBell = {
    /** The place of the medicine in `words.lines`. */
    index: number;
    isOn: boolean;
    /** True: an unread note about a private medicine holds it. Only somebody who may read that note ever gets true. */
    waits: boolean;
    /** "08:00", as many as the medicine has. */
    times: string[];
    minutesBefore: number;
    url: string;
};

/** "This may not go together with a medicine you keep private": only for a reader who may see both medicines. */
export type RxPrivateNote = {
    medicine: string;
    otherMedicine: string;
    isSerious: boolean;
    isRead: boolean;
    isShown: boolean;
    readUrl: string | null;
    showUrl: string | null;
};

export type RxPatientPaper = {
    barName: string | null;
    /** The person of the paper reads it, in the own login. */
    isOwn: boolean;
    listUrl: string;
    person: { name: string; hasLogin: boolean };
    words: Omit<RxPreview['words'], 'lines'> & { lines: RxPatientLine[] };
    state: 'valid' | 'replaced' | 'cancelled';
    endedOn: string | null;
    cancelReason: string | null;
    /** What the doctor wrote for the patient when this version took the place of the one before; null: the first version. */
    changeReason: string | null;
    newestUrl: string | null;
    /** Empty for a paper that does not count any more. */
    today: RxTodayLine[];
    firstDay: string | null;
    pdf: { isReady: boolean; url: string | null };
    versions: {
        version: number;
        date: string;
        isShown: boolean;
        url: string;
    }[];
    officePhone: string;
    /** Null: this reader sends no report, or the free days of the consult are over. */
    reportUrl: string | null;
    /** Sending medicines to a pharmacy; null: not this reader, not this paper, or no pharmacy works with us yet. */
    pharmacyUrl: string | null;
    /** Booking the next visit with this doctor; null without a date for it, or when this reader books nothing. */
    bookUrl: string | null;
    /** Null: this reader does not say when the medicine began. */
    startUrl: string | null;
    firstDayFrom: string | null;
    reminders: RxBell[];
    notes: RxPrivateNote[];
};
