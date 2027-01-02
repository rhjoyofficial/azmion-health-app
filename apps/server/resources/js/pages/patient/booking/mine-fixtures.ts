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
    NewDoctorPage,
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
    doctorActed: null,
    rules: {
        fullRefundHours: 24,
        lateRefundBp: 5000,
        lastHours: 2,
        maxMoves: 2,
        line: null,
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
    callClosed: null,
    recordingUrl: null,
    reviewUrl: null,
};

export const show: BookingShowPage = {
    booking: consult,
    doctorCannotCome: false,
    callNotHeld: null,
    earlier: [],
    listUrl: '/app/people/p1/bookings',
    barName: null,
    own,
};

/** The same page for somebody the bookings were only shared with. */
export const shared: BookingShowPage = {
    booking: consult,
    doctorCannotCome: false,
    callNotHeld: null,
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
        recordingUrl: null,
        reviewUrl: null,
    },
};

/** A call after a dangerous value that did not take place: nobody cancelled it (plan-WP-24 decision D24). */
export const alertCall: BookingShowPage = {
    ...cancelled,
    booking: { ...consult, status: 'cancelled', endsAt: null, feeTaka: 0 },
    callNotHeld: {
        title: 'The doctor tried to reach you',
        body: 'The call after your alert did not take place.',
        emergencyUrl: '/app/people/p1/emergency',
    },
    own: {
        ...cancelled.own!,
        bookedBy: { who: 'doctor', name: null },
        cancelledBy: null,
        refund: null,
        intake: null,
        voice: null,
        consent: null,
        bookAgainUrl: '/app/people/p1/book',
    },
};

/** The same for somebody who may not read the value: one sentence, and nothing that says there is more. */
export const callNotHeld: BookingShowPage = {
    ...alertCall,
    callNotHeld: {
        title: 'The call did not take place',
        body: null,
        emergencyUrl: null,
    },
};

export const list: BookingListViewPage = {
    tab: 'upcoming',
    bookings: {
        data: [
            {
                booking: consult,
                doctorCannotCome: false,
                callNotHeld: false,
                url: '/app/people/p1/bookings/b1',
                own: {
                    payBy: null,
                    checkedUntil: null,
                },
            },
            {
                booking: {
                    ...consult,
                    number: 'BK-27-0000124',
                    status: 'pending_payment',
                },
                doctorCannotCome: false,
                callNotHeld: false,
                url: '/app/people/p1/bookings/b2',
                own: {
                    payBy: '2027-01-15T06:10:00Z',
                    checkedUntil: null,
                },
            },
        ],
        meta: { limit: 20, next_cursor: null },
        links: { next: null },
    } as unknown as BookingListViewPage['bookings'],
    bookUrl: '/app/people/p1/book',
    barName: null,
    referrals: null,
};

/** A dearer doctor is offered at the same time: 1200 before, 1500 now, 100 of it in the wallet. */
export const offered: NewDoctorPage = {
    barName: null,
    kind: 'offer',
    version: 'v7',
    booking: consult,
    firstDoctor: consult.doctor,
    oldStart: consult.startsAt!,
    newDoctor: {
        name: 'ফারহানা ইয়াসমিন হক',
        title: 'ডা.',
        photoSmallUrl: null,
        bmdcNumber: 'A-654321',
    },
    oldTaka: 1200,
    newTaka: 1500,
    offer: {
        id: 'o1',
        until: '2027-01-15T06:30:00Z',
        serverNow: '2027-01-15T06:00:00Z',
        differenceTaka: 300,
        walletTaka: 100,
        leftTaka: 200,
        dueAllowed: true,
        checkedUntil: null,
        acceptUrl: '/app/people/p1/bookings/b1/new-doctor/accept',
        declineUrl: '/app/people/p1/bookings/b1/new-doctor/decline',
    },
    consent: {
        version: 3,
        locale: 'bn',
        title: 'পরামর্শের সম্মতি',
        body: 'আমি এই ডাক্তারের সাথে পরামর্শে রাজি।\n\nডাক্তার আমার স্বাস্থ্যের তথ্য দেখবেন।',
        giveUrl: null,
    },
    agreeUrl: null,
    cancel: { ...own.cancel!, shareBp: 10000, shareTaka: 1200 },
    bookingUrl: '/app/people/p1/bookings/b1',
};

/** A payment for the difference is still being looked at. */
export const offerChecked: NewDoctorPage = {
    ...offered,
    offer: {
        ...offered.offer!,
        checkedUntil: '2027-01-16T06:00:00Z',
        acceptUrl: null,
    },
};

/** Another doctor has it already, for less. */
export const given: NewDoctorPage = {
    ...offered,
    kind: 'new_doctor',
    newTaka: 1000,
    booking: { ...consult, feeTaka: 1000 },
    offer: null,
    consent: {
        ...offered.consent!,
        giveUrl: '/app/people/p1/bookings/b1/consent',
    },
};

/** The same doctor, another time. */
export const movedByDoctor: NewDoctorPage = {
    ...offered,
    kind: 'new_time',
    oldStart: '2027-01-16T03:00:00Z',
    newDoctor: null,
    oldTaka: null,
    newTaka: null,
    offer: null,
    consent: null,
    agreeUrl: '/app/people/p1/bookings/b1/new-time/ok',
};
