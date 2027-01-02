// The home page of a patient for the tests: one with nothing on it yet, and one with everything.
import type { HomeConsult, PatientHomePageProps } from '@/types/auth-pages';

const read = <T>(data: T) => ({ isRead: true, data });

export const emptyHome: PatientHomePageProps = {
    picker: null,
    emergencyUrl: '/app/people/p1/emergency',
    next: read(null),
    doctor: read({
        now: {
            state: 'open',
            waitMinutes: 5,
            opensAt: null,
            url: '/app/people/p1/instant',
        },
        bookUrl: '/app/people/p1/book',
        isNew: true,
    }),
    waits: read([]),
    ways: read({
        records: '/app/people/p1/vault',
        prescriptions: '/app/people/p1/prescriptions',
        family: '/app/family',
        support: '/app/support',
    }),
};

export const consult: HomeConsult = {
    id: 'b1',
    doctor: 'অধ্যাপক ডা. মোহাম্মদ আব্দুল্লাহ আল মামুন',
    startsAt: '2027-01-15T07:00:00Z',
    endsAt: '2027-01-15T07:30:00Z',
    day: 'today',
    mode: 'video',
    state: 'open',
    until: null,
    opensAt: null,
    needsForm: true,
    url: '/app/people/p1/bookings/b1',
    callUrl: '/app/people/p1/consults/c1/call',
    callClosed: null,
};

export const fullHome: PatientHomePageProps = {
    ...emptyHome,
    picker: {
        people: [
            {
                personId: 'p1',
                name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরী',
                kind: 'self',
                relationship: null,
                consentNeeded: false,
                consentUrl: null,
                pickUrl: '/app/people/p1/pick',
            },
            {
                personId: 'p2',
                name: 'নুসরাত জাহান',
                kind: 'dependant',
                relationship: 'daughter',
                consentNeeded: true,
                consentUrl: '/app/people/p2/consents/renew',
                pickUrl: '/app/people/p2/pick',
            },
        ],
        currentId: 'p1',
        addUrl: '/app/family',
    },
    next: read({
        running: null,
        coming: [
            consult,
            {
                ...consult,
                id: 'b2',
                doctor: 'ডা. ফারহানা হক',
                startsAt: '2027-01-17T04:00:00Z',
                endsAt: '2027-01-17T04:30:00Z',
                day: null,
                mode: 'audio',
                state: 'unpaid',
                until: '2027-01-15T07:10:00Z',
                needsForm: false,
                url: '/app/people/p1/bookings/b2',
                callUrl: null,
            },
        ],
        hasMore: true,
        listUrl: '/app/people/p1/bookings',
        watch: 'now',
    }),
    doctor: read({ ...emptyHome.doctor.data!, isNew: false }),
    waits: read([
        {
            key: 'dues',
            count: 2,
            taka: 1550,
            at: null,
            title: null,
            url: '/app/people/p1/dues',
        },
        {
            key: 'chat_fee',
            count: null,
            taka: 200,
            at: null,
            title: null,
            url: '/app/people/p1/doctor-chats/c1/pay',
        },
        {
            key: 'referrals',
            count: 1,
            taka: null,
            at: null,
            title: null,
            url: '/app/people/p1/referrals',
        },
        {
            key: 'follow_up',
            count: null,
            taka: null,
            at: '2027-01-22',
            title: null,
            url: '/app/people/p1/book?doctor=d1',
        },
        {
            key: 'invitation',
            count: 2,
            taka: null,
            at: null,
            title: null,
            url: '/app/invitations',
        },
        {
            key: 'notice',
            count: null,
            taka: null,
            at: '2027-01-15T05:00:00Z',
            title: 'আপনার নতুন প্রেসক্রিপশন এসেছে',
            url: '/app/notices',
        },
        {
            key: 'profile',
            count: 60,
            taka: null,
            at: null,
            title: null,
            url: '/app/account',
        },
    ]),
    ways: read({
        ...emptyHome.ways.data,
        videos: '/app/videos',
        helper: '/app/helper?person=p1',
        orders: '/app/people/p1/orders',
    }),
};

/** A patient in the line of "a doctor now". */
export const waitingHome: PatientHomePageProps = {
    ...emptyHome,
    next: read({
        running: {
            bookingId: 'b9',
            state: 'waiting',
            until: null,
            ahead: 2,
            waitMinutes: 12,
            url: '/app/people/p1/bookings/b9/queue',
            callUrl: null,
            callClosed: null,
        },
        coming: [],
        hasMore: false,
        listUrl: '/app/people/p1/bookings',
        watch: 'now',
    }),
    doctor: read({ ...emptyHome.doctor.data!, now: null, isNew: false }),
};
