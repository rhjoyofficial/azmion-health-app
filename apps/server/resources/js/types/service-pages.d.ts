// The props of the pages about orders at partner labs and pharmacies (WP-22). The server builds them in Services/Http/Support; the
// contract ServicePagesContract (in the page tests) holds both sides together.
import type { UploadRules } from '@/types/vault-pages';
import type { CursorMeta } from '@/kit/data/list-query';
import type { AccountConsentText, AreaChoices } from './accounts-pages';
import type { RefundTrack } from './payment-pages';

export type LabKind = 'lab_home_collection' | 'lab_walk_in';

export type OrderStatus =
    | 'requested'
    | 'accepted'
    | 'scheduled'
    | 'in_progress'
    | 'completed'
    | 'cancelled'
    | 'rejected';

export type OrderStep =
    | 'sample_taken'
    | 'packed'
    | 'on_the_way'
    | 'visit_begun';

/** PA-78. */
export type ServicesStartPage = {
    /** The name of the person this login orders for; null: the own person. */
    barName: string | null;
    /** Null: ordering at labs is closed. */
    labUrl: string | null;
    ordersUrl: string;
};

export type LabRow = { id: string; name: string; address: string | null };

export type LabTest = {
    id: string;
    nameBn: string;
    nameEn: string;
    taka: number;
};

export type VisitDay = { day: string; windows: string[] };

/** PA-65. The choices stand in the address (`kind`, `upazila`, `lab`); the order is a POST to `url`. */
export type LabOrderPage = {
    barName: string | null;
    kinds: LabKind[];
    kind: LabKind | null;
    upazilaId: string | null;
    places: AreaChoices;
    /** Null: no place is chosen yet, or nothing can be ordered. */
    labs: LabRow[] | null;
    lab: { id: string; name: string; tests: LabTest[] } | null;
    days: VisitDay[];
    url: string;
    /** Sent with the order: a second tap on the same page finds the order of the first. */
    formId: string;
};

/** PA-62: medicines of one prescription for a pharmacy. The place stands in the address (`upazila`); the order is a POST to `url`. */
export type PharmacyOrderPage = {
    barName: string | null;
    paperUrl: string;
    /** Why nothing can be sent now; null: it can. */
    whyNot: 'paper_ended' | 'already_sent' | 'no_medicine' | 'closed' | null;
    /** The order that is under way for this prescription. */
    orderUrl: string | null;
    versionId: string;
    medicines: { id: string; name: string; contents: string; dose: string }[];
    /** When medicines of this prescription were delivered before. */
    deliveredOn: string | null;
    upazilaId: string | null;
    places: AreaChoices;
    /** Null: no place is chosen yet, or nothing can be sent. */
    pharmacies: LabRow[] | null;
    /** The yes that goes with the order; null: there is no released text. */
    text: AccountConsentText | null;
    url: string;
    /** Sent with the order: a second tap on the same page finds the order of the first. */
    formId: string;
};

export type OrderKind =
    | LabKind
    | 'medicine'
    | 'nursing'
    | 'physio'
    | 'clinic_visit';

/** A list with "load more", as ListQuery::cursor() sends it. */
export type MoreList<T> = {
    data: T[];
    meta: CursorMeta;
    links: { next: string | null };
};

export type OrderFacts = {
    id: string;
    number: string;
    kind: OrderKind;
    partner: string | null;
    status: OrderStatus;
    step: OrderStep | null;
    /** Null: the partner has not named the price yet. */
    totalTaka: number | null;
    orderedAt: string;
    visitFrom: string | null;
    visitTo: string | null;
    /** Until when it can be paid; null: there is nothing to pay. */
    payBy: string | null;
    /** Until when the partner answers; then the order ends by itself. Null: nobody waits for it. */
    answerBy: string | null;
    moneyBack: 'on_its_way' | 'sent' | null;
};

export type OrderRow = { order: OrderFacts; url: string };

/** PA-70, the list. */
export type OrderListPage = {
    barName: string | null;
    orders: MoreList<OrderRow>;
    orderUrl: string;
};

export type OrderLine = {
    name: string;
    quantity: number;
    /** Tablets or capsules of a pharmacy; null: they are not counted. */
    pieces: number | null;
    /** Null: no pharmacy has answered, or this is no medicine. */
    isAvailable: boolean | null;
    /** Null: there is no price (yet). */
    taka: number | null;
};

export type OrderEvent = {
    at: string;
    status: OrderStatus;
    step: OrderStep | null;
    /** A word of `services.event.*`, never typed text. */
    note: string | null;
};

/** PA-70, one order. */
export type OrderShowPage = {
    barName: string | null;
    order: OrderFacts;
    /** Where the money is that goes back, as on the page of the payment; only for the login that paid. */
    refunds: RefundTrack[];
    lines: OrderLine[];
    history: OrderEvent[];
    address: string | null;
    visitor: { name: string; phone: string | null } | null;
    /** A payment for it is being looked at: do not pay again. */
    checkedUntil: string | null;
    /** The reports of the lab that this reader may open in the record. */
    reports: { title: string; url: string }[];
    payPageUrl: string | null;
    /** Null: this side cannot leave it by itself (any more). */
    cancelUrl: string | null;
    listUrl: string;
};

/** One order as the list of a partner shows it: no name, no address. */
export type PartnerOrderFacts = {
    id: string;
    number: string;
    kind: OrderKind;
    status: OrderStatus;
    step: OrderStep | null;
    sentAt: string | null;
    visitFrom: string | null;
    visitTo: string | null;
    /** Then the order ends by itself; null: it was answered. */
    answerBy: string | null;
};

export type PartnerOrderRow = {
    id: string;
    number: string;
    kind: OrderKind;
    status: OrderStatus;
    step: OrderStep | null;
    sentAt: string | null;
    visitFrom: string | null;
    visitTo: string | null;
    /** Then the order ends by itself; null: it was answered. */
    answerBy: string | null;
    tests: number;
    url: string;
};

export type PartnerTab = 'new' | 'open' | 'over';

/** AD-62. */
export type PartnerOrdersPage = {
    partner: string;
    isPaused: boolean;
    tab: PartnerTab;
    /** How many wait for an answer. */
    waiting: number;
    orders: MoreList<PartnerOrderRow>;
};

export type DeclineReason = 'no_time' | 'too_far' | 'cannot_do' | 'other';

export type WithdrawReason = 'wrong_person' | 'wrong_file' | 'unreadable';

/** A report the lab has added: that it is there, and no way to open it. */
export type PartnerReport = {
    keptAt: string;
    pages: number;
    withdrawnAt: string | null;
    /** Until when the lab itself may take it back; null: it cannot any more. */
    withdrawUntil: string | null;
    withdrawUrl: string | null;
};

/** AD-64: the lab compares name, age and number with its paper before it sends. */
export type PartnerReportPage = {
    number: string;
    partner: string;
    patient: { name: string | null; age: number | null };
    /** What the paper will be called in the record. */
    title: string;
    rules: UploadRules;
    openUrl: string;
    saveUrl: string;
    backUrl: string;
};

/** One medicine of an order, as the prescription says it, and what the pharmacy answered. */
export type PartnerMedicineLine = {
    id: string;
    name: string;
    contents: string;
    dose: string;
    /** Tablets or capsules for the whole course; null: they cannot be counted. */
    most: number | null;
    /** Null: not answered yet. */
    isAvailable: boolean | null;
    pieces: number | null;
    taka: number | null;
};

/** What a pharmacy reads of a prescription: the medicines of this order and who wrote them. */
export type PartnerMedicine = {
    doctor: string;
    bmdc: string;
    date: string;
    /** False: the doctor has changed or cancelled it, so nothing may be sent. */
    isValid: boolean;
    /** When medicines of this prescription were delivered before. */
    deliveredOn: string | null;
    totalTaka: number | null;
    /** Until when the patient can pay. */
    payBy: string | null;
    lines: PartnerMedicineLine[];
};

/** AD-63. */
export type PartnerOrderPage = {
    order: PartnerOrderFacts;
    /** Null: the order of a pharmacy is over. */
    patient: {
        name: string | null;
        age: number | null;
        sex: string | null;
    } | null;
    /** Null: the order is over, and the phone and the address are not the partner's business any more. */
    contact: {
        phone: string | null;
        address: string | null;
        area: string | null;
    } | null;
    /** Null: a lab, or the order is over. */
    medicine: PartnerMedicine | null;
    /** Of a lab. */
    lines: { name: string; quantity: number }[];
    shareTaka: number | null;
    history: OrderEvent[];
    visitor: { name: string; phone: string | null } | null;
    reasons: DeclineReason[];
    reports: PartnerReport[];
    withdrawReasons: WithdrawReason[];
    /** Where each tap goes; null: it means nothing now. */
    actions: {
        accept: string | null;
        decline: string | null;
        visitor: string | null;
        sample: string | null;
        /** The page that adds a report. */
        report: string | null;
        /** A pharmacy says what it has and for how much. */
        offer: string | null;
        packed: string | null;
        onTheWay: string | null;
        complete: string | null;
    };
    listUrl: string;
};

export type PartnerKind =
    | 'lab'
    | 'pharmacy'
    | 'nursing'
    | 'physio'
    | 'clinic'
    | 'hospital'
    | 'insurer';

export type PartnerStatus = 'active' | 'paused' | 'ended';

export type OfficePartnerRow = {
    id: string;
    name: string;
    kind: PartnerKind;
    status: PartnerStatus;
    isSample: boolean;
    /** Upazila and district; null: not written down yet. */
    place: string | null;
    openOrders: number;
    logins: number;
    url: string;
};

/** AD-47. */
export type OfficePartnersPage = {
    partners: MoreList<OfficePartnerRow>;
    /** What a new partner can be in this version. */
    kinds: PartnerKind[];
    createUrl: string;
};

export type OfficePartner = {
    id: string;
    name: string;
    kind: PartnerKind;
    status: PartnerStatus;
    isSample: boolean;
    place: string | null;
    openOrders: number;
    logins: number;
    url: string;
    upazilaId: string | null;
    areasServed: string[];
    phone: string | null;
    address: string | null;
    /** Sent with every change of the partner and of its price list. */
    version: string;
};

export type PriceLine = {
    id: string;
    code: string;
    nameEn: string;
    nameBn: string;
    taka: number;
    isActive: boolean;
    saveUrl: string | null;
};

export type PartnerLogin = {
    name: string | null;
    phoneMasked: string | null;
    since: string;
    removeUrl: string | null;
};

/** A question about our share that waits for its second person. */
export type WaitingShare = {
    /** In hundredths of a percent; null: the share that holds for all. */
    shareBp: number | null;
    askedBy: string | null;
    note: string;
    askedAt: string;
    endsAt: string;
    approveUrl: string | null;
    refuseUrl: string | null;
    /** Why this reader has no button. */
    whyNot: 'own_side' | 'asked_yourself' | null;
};

export type PartnerShareFacts = {
    /** Agreed with this partner; null: the one that holds for all. */
    ownBp: number | null;
    forAllBp: number;
    /** The reader works or worked there, under the same number or as the same person. */
    isOwnSide: boolean;
    waiting: WaitingShare | null;
};

/** AD-48. */
export type OfficePartnerPage = {
    partner: OfficePartner;
    places: AreaChoices;
    /** Null: only a lab has a price list. */
    prices: MoreList<PriceLine> | null;
    logins: PartnerLogin[];
    share: PartnerShareFacts;
    /** Where each tap goes; null: it means nothing now. */
    actions: {
        save: string | null;
        pause: string | null;
        resume: string | null;
        end: string | null;
        addPrice: string | null;
        addLogin: string | null;
        askShare: string | null;
    };
    listUrl: string;
};

/** One order as the office lists it: no name. */
export type OfficeOrderFacts = {
    id: string;
    number: string;
    /** Null: this reader sees the money of the order and nothing else. */
    kind: OrderKind | null;
    partner: string;
    status: OrderStatus;
    isPaid: boolean;
    /** Somebody has to phone: the prescription changed while the parcel was on its way. */
    isCallDue: boolean;
    /** The partner has let it wait for too long. */
    isLate: boolean;
    /** Then the order ends by itself; null: nobody waits for an answer. */
    answerBy: string | null;
    orderedAt: string;
    /** Null: the partner has not named the price yet. */
    totalTaka: number | null;
    moneyBack: 'on_its_way' | 'sent' | null;
};

export type OfficeOrderRow = {
    id: string;
    number: string;
    kind: OrderKind | null;
    partner: string;
    status: OrderStatus;
    isPaid: boolean;
    isCallDue: boolean;
    isLate: boolean;
    answerBy: string | null;
    orderedAt: string;
    totalTaka: number | null;
    moneyBack: 'on_its_way' | 'sent' | null;
    url: string;
};

/** AD-49, the list. */
export type OfficeOrdersPage = {
    orders: MoreList<OfficeOrderRow>;
    /** How many wait too long for their partner. */
    late: number;
    /** How many parcels somebody has to phone about. */
    toCall: number;
    /** False: this reader sees the money and not what was ordered. */
    seesOrders: boolean;
    owedUrl: string;
};

export type StopReason =
    | 'patient_asked'
    | 'partner_failed'
    | 'sample_spoiled'
    | 'other';

export type OfficeReport = {
    keptAt: string;
    pages: number;
    withdrawnAt: string | null;
    withdrawUrl: string | null;
};

/** What was ordered and how it went. */
export type OfficeOrderDetails = {
    visitFrom: string | null;
    visitTo: string | null;
    lines: { name: string; quantity: number }[];
    history: OrderEvent[];
    reports: OfficeReport[];
    withdrawReasons: WithdrawReason[];
    /** A POST that answers with an OrderPhone and is written down. */
    phoneUrl: string;
    /** Null: nobody has to phone. */
    handledUrl: string | null;
};

/** Whom to call about an order. */
export type OrderPhone = { name: string | null; number: string | null };

export type OfficeOrderMoney = {
    totalTaka: number;
    partnerTaka: number;
    ourTaka: number;
    /** What went back out of the partner's part. */
    partnerBackTaka: number;
    /** The part of the price that goes back, in hundredths of a percent; null: the order has not ended early. */
    backBp: number | null;
};

/** AD-49, one order. */
export type OfficeOrderPage = {
    order: OfficeOrderFacts;
    partner: { name: string; phone: string | null; url: string | null };
    /** Null: nobody has paid. */
    money: OfficeOrderMoney | null;
    /** Null: this reader sees the money only. */
    details: OfficeOrderDetails | null;
    /** Null: it is over, or it is an order of the reader's own side. */
    stop: {
        url: string;
        reasons: { reason: StopReason; givesBack: boolean }[];
    } | null;
    listUrl: string;
};

export type OwedRow = {
    id: string;
    name: string;
    kind: PartnerKind;
    status: PartnerStatus;
    /** For orders that are done. */
    readyTaka: number;
    /** For orders that are still open. */
    waitingTaka: number;
    url: string | null;
};

/** What we owe the partners; nothing is paid out here. */
export type OfficeOwedPage = {
    partners: MoreList<OwedRow>;
    readyTaka: number;
    waitingTaka: number;
    listUrl: string;
};

export type ServicePageComponents = {
    'patient/services/start': ServicesStartPage;
    'patient/services/lab': LabOrderPage;
    'patient/services/pharmacy': PharmacyOrderPage;
    'patient/orders/index': OrderListPage;
    'patient/orders/show': OrderShowPage;
    'admin/partner/index': PartnerOrdersPage;
    'admin/partner/show': PartnerOrderPage;
    'admin/partner/report': PartnerReportPage;
    'admin/partners/index': OfficePartnersPage;
    'admin/partners/show': OfficePartnerPage;
    'admin/service-orders/index': OfficeOrdersPage;
    'admin/service-orders/show': OfficeOrderPage;
    'admin/service-orders/owed': OfficeOwedPage;
};
