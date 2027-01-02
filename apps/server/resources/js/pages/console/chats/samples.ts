// What the pages of the chats and of the office get in the tests. The words are made up.
import type { WorkChat, WorkInbox, WorkNumbers } from '@/types/work-pages';

export const inbox: WorkInbox = {
    serverNow: '2027-01-15T06:00:00Z',
    isOnShift: true,
    waiting: [
        {
            id: 'c1',
            since: '2027-01-15T04:00:00Z',
            dueAt: '2027-01-15T05:00:00Z',
            claimUrl: '/console/chats/c1/claim',
        },
    ],
    mine: [
        {
            id: 'c2',
            since: '2027-01-15T04:00:00Z',
            dueAt: '2027-01-15T08:00:00Z',
            patientName: 'Rahima Begum',
            status: 'assigned',
            url: '/console/chats/c2',
        },
    ],
    ofShift: [],
};

export const heldByOther: WorkInbox['ofShift'][number] = {
    id: 'c3',
    since: '2027-01-15T04:00:00Z',
    dueAt: '2027-01-15T08:00:00Z',
    doctorName: 'Kamal Uddin',
    takeBackUrl: '/console/chats/c3/take-back',
};

export const chat: WorkChat = {
    id: 'c1',
    helperLevel: null,
    since: '2027-01-15T04:00:00Z',
    dueAt: '2027-01-15T08:00:00Z',
    status: 'assigned',
    patient: {
        name: 'Rahima Begum',
        age: 36,
        sex: 'female',
        allergies: ['Penicillin'],
    },
    lines: [
        {
            id: 'm1',
            side: 'patient',
            text: 'Is my sugar too high?',
            hasFile: false,
            doctor: null,
            at: '2027-01-15T04:00:00Z',
        },
        {
            id: 'm2',
            side: 'patient',
            text: null,
            hasFile: true,
            doctor: null,
            at: '2027-01-15T04:01:00Z',
        },
    ],
    urls: {
        answer: '/console/chats/c1/answer',
        giveBack: '/console/chats/c1/give-back',
        emergency:
            '/console/emergency-access/ask?place=doctor_chat&place_id=c2',
        back: '/console/chats',
    },
};

const none = {
    consults: 0,
    waitSeconds: null,
    lengthSeconds: null,
    noShows: 0,
};

export const numbers: WorkNumbers = {
    spans: {
        today: none,
        week: none,
        month: {
            consults: 12,
            waitSeconds: 300,
            lengthSeconds: 610,
            noShows: 1,
        },
    },
    stars: null,
    countedAt: '2027-01-15T06:00:00Z',
    hiddenUnder: null,
};
