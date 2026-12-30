// Made-up bookings for the tests of the list and the page of a booking (group B). Test files only.
import {
    consentStep,
    intakeStep,
    voiceStep,
} from '@/kit/booking/test-fixtures';
import type {
    BookingFacts,
    BookingListViewPage,
    BookingOwnPart,
    BookingShowPage,
} from '@/types/booking-pages';

export const consult: BookingFacts = {
    number: 'BK-27-0000123',
    doctor: {
        name: 'মোহাম্মদ আনিসুর রহমান খান',
        title: 'ডা.',
        photoSmallUrl: null,
        bmdcNumber: 'A-123456',
        speciality: 'হৃদরোগ ও মেডিসিন বিশেষজ্ঞ',
    },
    // Sunday 17/01/2027, 9:00 to 9:30 in Dhaka.
    startsAt: '2027-01-17T03:00:00Z',
    endsAt: '2027-01-17T03:30:00Z',
    mode: 'video',
    label: 'first',
    status: 'confirmed',
    feeTaka: 1200,
};

export const own: BookingOwnPart = {
    version: 'v7',
    bookedBy: { who: 'viewer', name: null },
    movedBy: null,
    cancelledBy: null,
    checkedUntil: null,
    refund: null,
    move: {
        url: '/app/people/p1/bookings/b1/move',
        movesLeft: 2,
        until: '2027-01-17T01:00:00Z',
        day: '2027-01-18',
        days: [
            { day: '2027-01-17', free: 0 },
            { day: '2027-01-18', free: 2 },
            { day: '2027-01-19', free: 5 },
        ],
        times: [
            {
                id: 's1',
                startsAt: '2027-01-18T04:00:00Z',
                endsAt: '2027-01-18T04:30:00Z',
                modes: ['video'],
            },
            {
                id: 's2',
                startsAt: '2027-01-18T05:00:00Z',
                endsAt: '2027-01-18T05:30:00Z',
                modes: ['video', 'audio'],
            },
        ],
    },
    cancel: {
        url: '/app/people/p1/bookings/b1/cancel',
        shareBp: 5000,
        shareTaka: 600,
        dueTaka: 0,
        asksRefundTo: true,
        paidBy: { who: 'viewer', name: null },
    },
    rules: {
        fullRefundHours: 24,
        lateRefundBp: 5000,
        lastHours: 2,
        maxMoves: 2,
    },
    readers: null,
    formClosed: null,
    intake: {
        ...intakeStep,
        answers: [{ question: 'problem', answer: 'দুই দিন ধরে জ্বর' }],
        version: 'f1',
    },
    voice: voiceStep,
    consent: { ...consentStep, state: 'given', giveUrl: null },
    waitUrl: null,
    bookAgainUrl: null,
    callUrl: '/app/people/p1/consults/c1/call',
    reviewUrl: null,
};

export const show: BookingShowPage = {
    booking: consult,
    doctorCannotCome: false,
    earlier: [],
    listUrl: '/app/people/p1/bookings',
    barName: null,
    own,
};

/** The same page for somebody the bookings were only shared with. */
export const shared: BookingShowPage = {
    booking: consult,
    doctorCannotCome: false,
    earlier: [],
    listUrl: '/app/people/p1/bookings',
    barName: null,
};

/** As the server sends it when the doctor cannot come: all of the fee, and a move that does not count. */
export const doctorOut: BookingShowPage = {
    ...show,
    doctorCannotCome: true,
    own: {
        ...own,
        move: { ...own.move!, movesLeft: null, until: null },
        cancel: { ...own.cancel!, shareBp: 10000, shareTaka: 1200 },
    },
};

export const cancelled: BookingShowPage = {
    ...show,
    booking: { ...consult, status: 'cancelled' },
    own: {
        ...own,
        cancelledBy: { who: 'viewer', name: null },
        refund: {
            state: 'on_its_way',
            taka: 600,
            walletTaka: 0,
            nettedTaka: 0,
            reason: 'patient_cancel',
            decidedAt: '2027-01-15T06:00:00Z',
        },
        move: null,
        cancel: null,
        bookAgainUrl: '/app/people/p1/book?doctor=d1',
        callUrl: null,
        reviewUrl: null,
    },
};

export const list: BookingListViewPage = {
    tab: 'upcoming',
    bookings: {
        data: [
            {
                booking: consult,
                doctorCannotCome: false,
                url: '/app/people/p1/bookings/b1',
                own: { payBy: null, checkedUntil: null },
            },
            {
                booking: {
                    ...consult,
                    number: 'BK-27-0000124',
                    status: 'pending_payment',
                },
                doctorCannotCome: false,
                url: '/app/people/p1/bookings/b2',
                own: { payBy: '2027-01-15T06:10:00Z', checkedUntil: null },
            },
        ],
        meta: { limit: 20, next_cursor: null },
        links: { next: null },
    } as unknown as BookingListViewPage['bookings'],
    bookUrl: '/app/people/p1/book',
    barName: null,
};
