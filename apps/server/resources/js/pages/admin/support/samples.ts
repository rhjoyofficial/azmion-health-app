// The pages of the support desk as the server gives them, for the tests of this folder.
import type { Paginated } from '@/kit/data/list-query';
import type {
    AlarmPhonesPage,
    ContactCase,
    ContactListPage,
    ContactMessagePage,
    ContactRow,
    SupportInboxPage,
    SupportTaskRow,
    SupportTasksPage,
    SupportThreadPage,
    SupportThreadRow,
} from '@/types/support-pages';

function pageOf<T>(data: T[]): Paginated<T> {
    return {
        data,
        meta: { page: 1, limit: 20, total: data.length, last_page: 1 },
        links: { first: null, last: null, prev: null, next: null },
    };
}

const AT = '2027-01-15T06:00:00Z';
export const THREAD_URL = '/admin/support/threads/t-1';

export function threadRow(
    values: Partial<SupportThreadRow> = {},
): SupportThreadRow {
    return {
        id: 't-1',
        kind: 'chat',
        name: 'Rahima Begum',
        state: 'waiting',
        lastAt: AT,
        callAt: null,
        isUrgent: false,
        handledBy: null,
        url: THREAD_URL,
        ...values,
    };
}

export function inboxPage(
    values: Partial<SupportInboxPage> = {},
): SupportInboxPage {
    return {
        list: pageOf([
            threadRow(),
            threadRow({ id: 't-2', name: null, kind: 'call_back', callAt: AT }),
        ]),
        urgent: [],
        wakesNobody: false,
        phonesUrl: null,
        ...values,
    };
}

export function threadPage(
    values: Partial<SupportThreadPage['thread']> = {},
): SupportThreadPage {
    return {
        thread: {
            id: 't-1',
            kind: 'chat',
            name: 'Rahima Begum',
            who: 'patient',
            phone: '01XXXXXX123',
            state: 'waiting',
            isOwnSide: false,
            isUrgent: false,
            urgentAt: null,
            urgentBefore: null,
            seenBy: null,
            handledBy: null,
            callAt: null,
            taskState: null,
            createdAt: AT,
            lines: [
                {
                    id: 'l-1',
                    isOurs: false,
                    body: 'My father has chest pain',
                    at: AT,
                    by: null,
                },
            ],
            before: null,
            ...values,
        },
        urls: {
            take: `${THREAD_URL}/take`,
            write: `${THREAD_URL}/messages`,
            close: `${THREAD_URL}/close`,
            seen: `${THREAD_URL}/seen`,
            number: `${THREAD_URL}/number`,
        },
        listUrl: '/admin/support',
    };
}

export function taskRow(values: Partial<SupportTaskRow> = {}): SupportTaskRow {
    return {
        id: 'k-1',
        kind: 'undelivered',
        state: 'open',
        dueAt: AT,
        isLate: true,
        name: 'Rahima Begum',
        phone: '01XXXXXX123',
        isForPerson: true,
        tries: 1,
        note: 'No answer',
        handledBy: null,
        isMine: false,
        endedBy: null,
        endedAt: null,
        caseUrl: null,
        isOwnSide: false,
        isNobodyElse: false,
        bookingUrl: '/admin/bookings/b-1',
        ...values,
    };
}

export const tasksPage = (
    rows: SupportTaskRow[] = [taskRow()],
): SupportTasksPage => ({
    list: pageOf(rows),
    tasksUrl: '/admin/support/tasks',
});

export const phonesPage = (
    values: Partial<AlarmPhonesPage> = {},
): AlarmPhonesPage => ({
    phones: [
        {
            place: 0,
            name: 'Night duty 1',
            phone: '01XXXXXX001',
            isLoginClosed: true,
        },
    ],
    most: 5,
    waiting: null,
    phonesUrl: '/admin/support/alarm-phones',
    ...values,
});

export const MESSAGE_URL = '/admin/support/contact/m-1';

export function contactRow(values: Partial<ContactRow> = {}): ContactRow {
    return {
        id: 'm-1',
        number: 'MSG-2027-000001',
        topic: 'question',
        state: 'open',
        createdAt: AT,
        dueAt: AT,
        isLate: false,
        isUrgent: false,
        handledBy: null,
        url: MESSAGE_URL,
        ...values,
    };
}

export function contactList(
    values: Partial<ContactListPage> = {},
): ContactListPage {
    return {
        list: pageOf([
            contactRow(),
            contactRow({
                id: 'm-2',
                number: 'MSG-2027-000002',
                topic: 'complaint',
                url: null,
            }),
        ]),
        urgent: [],
        videos: [],
        topics: ['question', 'complaint', 'shown_in_video', 'my_data', 'other'],
        ...values,
    };
}

export function contactMessage(
    values: Partial<ContactCase> = {},
    page: Partial<ContactMessagePage> = {},
): ContactMessagePage {
    return {
        message: {
            id: 'm-1',
            number: 'MSG-2027-000001',
            topic: 'complaint',
            state: 'in_progress',
            words: 'Nobody called me back.',
            language: 'en',
            name: 'Karim Uddin',
            phone: '+880••••••••91',
            email: null,
            createdAt: AT,
            dueAt: AT,
            isLate: false,
            urgentAt: null,
            seenBy: null,
            handledBy: 'Mina Lead',
            isMine: true,
            isHandedOver: false,
            outcome: null,
            endedBy: null,
            endedAt: null,
            video: null,
            complaint: null,
            may: {
                take: false,
                handOver: false,
                done: false,
                complaint: true,
                spam: false,
            },
            ...values,
        },
        topics: ['doctor_conduct', 'other'],
        colleagues: [{ id: 'u-7', name: 'Omar Office' }],
        doctors: null,
        listUrl: '/admin/support/contact',
        urls: {
            take: `${MESSAGE_URL}/take`,
            seen: `${MESSAGE_URL}/seen`,
            handOver: `${MESSAGE_URL}/hand-over`,
            complaint: `${MESSAGE_URL}/complaint`,
            done: `${MESSAGE_URL}/done`,
            spam: `${MESSAGE_URL}/spam`,
            number: `${MESSAGE_URL}/number`,
        },
        ...page,
    };
}
