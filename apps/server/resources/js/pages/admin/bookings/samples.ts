// Invented rows for the tests and pictures of the office pages (AD-15). No real person stands here.
import type {
    OfficeBookingPage,
    OfficeBookingRow,
    OfficeBookingsPage,
} from '@/types/booking-pages';

export const masked: OfficeBookingRow = {
    number: 'BK-2701-000143',
    patientName: 'Rahima Khatun',
    phone: '01••••••321',
    phoneOf: null,
    phoneName: null,
    bookedBy: { who: 'helper', name: 'Kamal Hossain' },
    doctorName: 'Dr. Salma Begum',
    startsAt: '2027-01-17T03:00:00Z',
    mode: 'video',
    status: 'confirmed',
    feeTaka: 500,
    doctorCannotCome: false,
    standsAgain: false,
    planChanged: true,
    doctorLocked: false,
    calledAt: null,
    calledByName: null,
    calledUrl: null,
    url: '/admin/bookings/b-1',
};

export const toCall: OfficeBookingRow = {
    ...masked,
    number: 'BK-2701-000207',
    patientName: 'মোছাম্মৎ আনোয়ারা বেগম চৌধুরী',
    phone: '01712345678',
    phoneOf: 'manager',
    phoneName: 'Kamal Hossain',
    doctorCannotCome: true,
    planChanged: false,
    calledUrl: '/admin/bookings/b-2/called',
    url: '/admin/bookings/b-2',
};

export const called: OfficeBookingRow = {
    ...toCall,
    number: 'BK-2701-000098',
    patientName: null,
    phoneOf: 'patient',
    phoneName: null,
    doctorCannotCome: false,
    standsAgain: true,
    doctorLocked: true,
    calledAt: '2027-01-16T05:30:00Z',
    calledByName: 'Rafiq Hasan',
    calledUrl: null,
    url: '/admin/bookings/b-3',
};

export function officeList(
    rows: OfficeBookingRow[],
    next: string | null = null,
): OfficeBookingsPage {
    return {
        bookings: {
            data: rows,
            meta: {
                limit: 25,
                has_more: next !== null,
                next_cursor: next === null ? null : 'c2',
            },
            links: { next },
        },
    };
}

export const onePage: OfficeBookingPage = {
    booking: toCall,
    version: '"v1"',
    steps: [
        {
            to: 'pending_payment',
            at: '2027-01-15T04:00:00Z',
            byStaffName: null,
        },
        {
            to: 'confirmed',
            at: '2027-01-15T04:06:00Z',
            byStaffName: 'Rafiq Hasan',
        },
    ],
    earlier: [
        {
            from: '2027-01-16T03:00:00Z',
            to: '2027-01-17T03:00:00Z',
            movedAt: '2027-01-15T10:00:00Z',
            doctorCouldNotCome: true,
        },
    ],
    refund: null,
    cancelReason: null,
    doctorOut: null,
    cannotComeUrl: null,
    cancel: {
        url: '/admin/bookings/b-2/cancel',
        ruleBp: 5000,
        ruleTaka: 250,
    },
    noShow: null,
    askRefundUrl: null,
    listUrl: '/admin/bookings?filter[day]=2027-01-17',
};

/** The same one after its time: the patient did not come, and the rule kept the price. */
export const missed: OfficeBookingPage = {
    ...onePage,
    booking: {
        ...toCall,
        status: 'no_show_patient',
        doctorCannotCome: false,
        calledUrl: null,
    },
    steps: [
        ...onePage.steps,
        {
            to: 'no_show_patient',
            at: '2027-01-17T03:10:00Z',
            byStaffName: null,
        },
    ],
    cancel: null,
    noShow: {
        party: 'patient',
        detectedAt: '2027-01-17T03:10:00Z',
        overriddenAt: null,
        overriddenBy: null,
        overrideReason: null,
        overrideUrl: '/admin/bookings/b-2/no-show',
        isSettled: false,
        refundUrl: null,
    },
};
