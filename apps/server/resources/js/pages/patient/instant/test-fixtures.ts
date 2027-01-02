// What the server sends to the two pages of "a doctor now", as their tests see it.
import type { InstantStartPage, InstantWaitPage } from '@/types/queue-pages';

const help = {
    number: '999',
    helplines: [
        {
            id: 'h1',
            nameBn: 'স্বাস্থ্য বাতায়ন',
            nameEn: 'Health line',
            number: '16263',
            available: null,
        },
    ],
    hospitals: [],
};

export const startPage: InstantStartPage = {
    barName: null,
    state: 'open',
    waitMinutes: 16,
    opensAt: null,
    bookingOpen: true,
    coverage: 'covered',
    outsideText: null,
    profileUrl: '/app/account',
    consentUrl: null,
    consentWaits: null,
    modes: [
        { mode: 'video', feeTaka: 300 },
        { mode: 'audio', feeTaka: 250 },
    ],
    dangerUrl: null,
    dangerCheckId: 'd1',
    isUrgent: false,
    joinUrl: '/app/people/p1/instant',
    runningUrl: null,
    bookUrl: '/app/people/p1/book',
    emergencyUrl: '/app/people/p1/emergency',
    help,
};

export const waitPage: InstantWaitPage = {
    barName: null,
    serverNow: '2027-01-15T06:00:00Z',
    bookingId: 'b1',
    state: 'waiting',
    ahead: 2,
    waitMinutes: 16,
    waitUntil: '2027-01-15T06:20:00Z',
    doctor: null,
    callUrl: null,
    callClosed: null,
    feeTaka: 300,
    leave: {
        url: '/app/people/p1/bookings/b1/queue',
        shareBp: 10000,
        shareTaka: 300,
        dueTaka: 0,
        asksRefundTo: true,
        paidBy: { who: 'viewer', name: null },
    },
    bookingUrl: '/app/people/p1/bookings/b1',
    emergencyUrl: '/app/people/p1/emergency',
    help,
};
