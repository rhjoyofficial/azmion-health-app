// The pages of the support desk as the server gives them, for the tests of this folder.
import { pageOf } from '@/kit/test/admin';
import type {
    AlarmPhonesPage,
    SupportInboxPage,
    SupportTaskRow,
    SupportTasksPage,
    SupportThreadPage,
    SupportThreadRow,
} from '@/types/support-pages';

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
