// The pages of complaints as the server gives them, for the tests of this folder.
import type { Paginated } from '@/kit/data/list-query';
import type {
    ComplaintPage,
    ComplaintRow,
    ComplaintsPage,
    OwnComplaintPage,
    OwnComplaintsPage,
    QuestionPage,
} from '@/types/complaint-pages';

function pageOf<T>(data: T[]): Paginated<T> {
    return {
        data,
        meta: { page: 1, limit: 20, total: data.length, last_page: 1 },
        links: { first: null, last: null, prev: null, next: null },
    };
}

export const AT = '2027-01-15T06:00:00Z';
const DUE = '2027-01-22T17:59:59Z';
export const OWN_URL = '/app/complaints';
export const CASE_URL = '/admin/complaints/c-1';

const notice = {
    hours: { from: '09:00', to: '21:00' },
    isOpen: true,
    phone: '+8809610000000',
    help: { number: '999', helplines: [] },
};

export function ownList(
    values: Partial<OwnComplaintsPage> = {},
): OwnComplaintsPage {
    return {
        ...notice,
        list: pageOf([
            {
                id: 'c-1',
                number: 'CMP-2027-000001',
                topic: 'no_show',
                state: 'received',
                createdAt: AT,
                dueAt: DUE,
                url: `${OWN_URL}/c-1`,
            },
        ]),
        topics: ['doctor_conduct', 'no_show', 'other'],
        visits: [
            { id: 'b-1', at: AT, doctor: 'Dr. Karim', person: 'Rahima Begum' },
            { id: 'b-2', at: null, doctor: 'Dr. Salma', person: null },
        ],
        fileUrl: OWN_URL,
        ...values,
    };
}

export function ownOne(
    values: Partial<OwnComplaintPage['complaint']> = {},
): OwnComplaintPage {
    return {
        ...notice,
        complaint: {
            id: 'c-1',
            number: 'CMP-2027-000001',
            topic: 'no_show',
            state: 'received',
            createdAt: AT,
            dueAt: DUE,
            words: 'Nobody came',
            lines: [
                {
                    id: 'l-1',
                    isOurs: false,
                    body: null,
                    at: AT,
                    step: 'received',
                },
            ],
            readsAnswers: true,
            canWrite: true,
            canAccept: false,
            reopenUntil: null,
            isDanger: false,
            ...values,
        },
        urls: {
            write: `${OWN_URL}/c-1/messages`,
            accept: `${OWN_URL}/c-1/accept`,
            reopen: `${OWN_URL}/c-1/reopen`,
        },
        listUrl: OWN_URL,
    };
}

export function caseRow(values: Partial<ComplaintRow> = {}): ComplaintRow {
    return {
        id: 'c-1',
        number: 'CMP-2027-000001',
        topic: 'no_show',
        state: 'open',
        isClinical: false,
        isUrgent: false,
        createdAt: AT,
        dueAt: DUE,
        isLate: false,
        handledBy: null,
        url: CASE_URL,
        ...values,
    };
}

export function caseList(values: Partial<ComplaintsPage> = {}): ComplaintsPage {
    return {
        list: pageOf([
            caseRow({ isLate: true }),
            caseRow({
                id: 'c-2',
                number: 'CMP-2027-000002',
                isClinical: true,
                url: null,
            }),
        ]),
        urgent: [],
        fileUrl: '/admin/complaints/list',
        ...values,
    };
}

const doctor = {
    name: 'Dr. Karim',
    complaints: 2,
    peopleThatDay: 1,
    isHeard: false,
};

export function caseOne(
    values: Partial<ComplaintPage['complaint']> = {},
    page: Partial<ComplaintPage> = {},
): ComplaintPage {
    return {
        complaint: {
            id: 'c-1',
            number: 'CMP-2027-000001',
            topic: 'no_show',
            state: 'acknowledged',
            isClinical: false,
            words: 'Nobody came',
            answer: null,
            name: 'Rahima Begum',
            who: 'patient',
            phone: '01XXXXXX123',
            email: null,
            createdAt: AT,
            dueAt: DUE,
            isLate: false,
            resolvedAt: null,
            reopened: 0,
            urgentAt: null,
            seenBy: null,
            handledBy: 'Nadia Office',
            isMine: true,
            doctor,
            colleague: null,
            visitAt: AT,
            hasVisit: true,
            refundUrl: null,
            lines: [
                {
                    id: 'l-1',
                    at: AT,
                    by: null,
                    isFromPerson: true,
                    isForPerson: true,
                    state: 'open',
                    changed: [],
                    note: null,
                },
                {
                    id: 'l-2',
                    at: AT,
                    by: 'Nadia Office',
                    isFromPerson: false,
                    isForPerson: false,
                    state: 'acknowledged',
                    changed: ['assigned_to', 'booking_id', 'consult_id'],
                    note: 'The network was down',
                },
            ],
            questions: [
                {
                    id: 'q-1',
                    question: 'Were you there?',
                    namesVisit: false,
                    askedBy: 'Nadia Office',
                    askedAt: AT,
                    answerBy: DUE,
                    answer: 'I was late',
                    answeredAt: AT,
                },
            ],
            colleagues: [{ id: 'u-2', name: 'Karim Office' }],
            may: {
                take: false,
                unmark: false,
                nameVisit: true,
                addVisit: false,
                ask: true,
            },
            ...values,
        },
        topics: ['no_show', 'staff_conduct', 'other'],
        visitFound: null,
        askDays: 3,
        incident: {
            kinds: ['medication', 'delay', 'other'],
            severities: ['near_miss', 'moderate', 'severe'],
            wordsMin: 20,
        },
        recording: null,
        aidsUrl: null,
        urls: {
            self: CASE_URL,
            take: `${CASE_URL}/take`,
            seen: `${CASE_URL}/seen`,
            note: `${CASE_URL}/notes`,
            topic: `${CASE_URL}/topic`,
            visit: `${CASE_URL}/visit`,
            reply: `${CASE_URL}/reply`,
            clinical: `${CASE_URL}/clinical`,
            ask: `${CASE_URL}/ask-doctor`,
            resolve: `${CASE_URL}/resolve`,
            escalate: `${CASE_URL}/escalate`,
            number: `${CASE_URL}/number`,
        },
        listUrl: '/admin/complaints',
        ...page,
    };
}

export function questionOne(
    values: Partial<QuestionPage['question']> = {},
): QuestionPage {
    return {
        question: {
            id: 'q-1',
            askedAt: AT,
            answerBy: DUE,
            answeredAt: null,
            isLate: false,
            question: 'How do you begin a visit?',
            answer: null,
            visitAt: null,
            ...values,
        },
        answerUrl: '/console/questions/q-1/answer',
        listUrl: '/console/questions',
    };
}
