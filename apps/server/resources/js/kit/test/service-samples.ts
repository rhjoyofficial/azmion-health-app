// What the pages about orders at partners are drawn with in the tests (plan-WP-22): the unit tests and the browser look at the same.
import type {
    MoreList,
    OfficeOrderPage,
    OfficeOrdersPage,
    OfficeOwedPage,
    PartnerOrderPage,
    PharmacyOrderPage,
} from '@/types/service-pages';

export const pharmacyPage: PharmacyOrderPage = {
    barName: null,
    paperUrl: '/app/prescriptions/r1',
    whyNot: null,
    orderUrl: null,
    versionId: 'v1',
    medicines: [
        {
            id: 'i1',
            name: 'NAPA 500 mg',
            contents: 'PARACETAMOL 500 mg',
            dose: '1 tablet in the morning, 5 days',
        },
        {
            id: 'i2',
            name: 'MOXACIL 250 mg',
            contents: 'AMOXICILLIN 250 mg',
            dose: '1 capsule at night, 5 days',
        },
    ],
    deliveredOn: null,
    upazilaId: 'u1',
    places: {
        districts: [{ id: 'd1', name: 'Dhaka' }],
        upazilas: [{ id: 'u1', districtId: 'd1', name: 'Savar' }],
    },
    pharmacies: [{ id: 'p1', name: 'Green Pharmacy', address: 'Main road' }],
    text: {
        key: 'pharmacy_send',
        version: 1,
        locale: 'en',
        required: true,
        title: 'Consent to send a prescription',
        body: ['I agree.'],
        isDraft: true,
    },
    url: '/app/prescriptions/r1/pharmacy',
    formId: 'f1',
};

export const DESK = '/admin/partner/orders/o1';
export const medicineLine = {
    id: 'l1',
    name: 'NAPA 500 mg',
    contents: 'PARACETAMOL 500 mg',
    dose: '1 tablet, morning and night, 5 days',
    most: 10,
    isAvailable: null,
    pieces: null,
    taka: null,
} as const;
export const medicineDesk: PartnerOrderPage = {
    order: {
        id: 'o1',
        number: 'SO-2027-000001',
        kind: 'medicine',
        status: 'requested',
        step: null,
        sentAt: '2027-01-15T06:00:00Z',
        visitFrom: null,
        visitTo: null,
        answerBy: '2027-01-16T06:00:00Z',
    },
    patient: { name: 'Rahima Begum', age: 36, sex: 'female' },
    contact: {
        phone: '+8801711000111',
        address: 'House 7',
        area: 'Savar, Dhaka',
    },
    medicine: {
        doctor: 'Dr. Karim',
        bmdc: 'A-12345',
        date: '2027-01-15',
        isValid: true,
        deliveredOn: null,
        totalTaka: null,
        payBy: null,
        lines: [
            medicineLine,
            { ...medicineLine, id: 'l2', name: 'COUGH SYRUP', most: null },
            { ...medicineLine, id: 'l3', name: 'MOXACIL 250 mg' },
        ],
    },
    lines: [],
    shareTaka: null,
    history: [
        {
            at: '2027-01-15T06:00:00Z',
            status: 'requested',
            step: null,
            note: 'sent_to_pharmacy',
        },
    ],
    visitor: null,
    reasons: ['no_time'],
    reports: [],
    withdrawReasons: [],
    actions: {
        accept: null,
        decline: `${DESK}/decline`,
        visitor: null,
        sample: null,
        report: null,
        offer: `${DESK}/offer`,
        packed: null,
        onTheWay: null,
        complete: null,
    },
    listUrl: '/admin/partner/orders',
};

export const OFFICE = '/admin/service-orders/o1';
export const listOf = <T>(...data: T[]): MoreList<T> => ({
    data,
    meta: { limit: 20, has_more: false, next_cursor: null },
    links: { next: null },
});
export const officeOrder = {
    id: 'o1',
    number: 'SO-20270115-0001',
    kind: 'lab_home_collection',
    partner: 'Green Lab',
    status: 'requested',
    isPaid: true,
    isCallDue: false,
    isLate: true,
    answerBy: '2027-01-16T06:00:00Z',
    orderedAt: '2027-01-15T06:00:00Z',
    totalTaka: 1000,
    moneyBack: null,
} as const;
export const officeOrders: OfficeOrdersPage = {
    orders: listOf({ ...officeOrder, url: OFFICE }),
    late: 1,
    toCall: 0,
    seesOrders: true,
    owedUrl: '/admin/service-orders/owed',
};
export const officeOrderPage: OfficeOrderPage = {
    order: officeOrder,
    partner: {
        name: 'Green Lab',
        phone: '02-9876543',
        url: '/admin/partners/p1',
    },
    money: {
        totalTaka: 1000,
        partnerTaka: 850,
        ourTaka: 150,
        partnerBackTaka: 0,
        backBp: null,
    },
    details: {
        visitFrom: '2027-01-17T03:00:00Z',
        visitTo: '2027-01-17T05:00:00Z',
        lines: [{ name: 'Blood sugar', quantity: 1 }],
        history: [
            {
                at: '2027-01-15T06:00:00Z',
                status: 'requested',
                step: null,
                note: 'sent',
            },
        ],
        reports: [
            {
                keptAt: '2027-01-16T06:00:00Z',
                pages: 2,
                withdrawnAt: null,
                withdrawUrl: `${OFFICE}/report/r1/withdraw`,
            },
        ],
        withdrawReasons: ['wrong_person', 'wrong_file', 'unreadable'],
        phoneUrl: `${OFFICE}/phone`,
        handledUrl: null,
    },
    stop: {
        url: `${OFFICE}/stop`,
        reasons: [
            { reason: 'patient_asked', givesBack: false },
            { reason: 'partner_failed', givesBack: true },
        ],
    },
    listUrl: '/admin/service-orders',
};
export const officeOwed: OfficeOwedPage = {
    partners: listOf({
        id: 'p1',
        name: 'Green Lab',
        kind: 'lab',
        status: 'active',
        readyTaka: 850,
        waitingTaka: 0,
        url: null,
    }),
    readyTaka: 850,
    waitingTaka: 0,
    listUrl: '/admin/service-orders',
};
