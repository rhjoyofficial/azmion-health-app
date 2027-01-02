// Invented rows for the tests and pictures of the doctor's pages. No real person stands here.
import type {
    CannotComePage,
    ConsoleBookingPage,
    ConsoleBookingRow,
    ConsoleBookingsPage,
} from '@/types/booking-pages';

export const visit: ConsoleBookingRow = {
    patientName: 'মোছাম্মৎ আনোয়ারা বেগম চৌধুরী',
    patientAge: 62,
    patientSex: 'female',
    startsAt: '2027-01-17T03:00:00Z',
    endsAt: '2027-01-17T03:15:00Z',
    mode: 'video',
    label: 'first',
    status: 'confirmed',
    hasForm: true,
    hasVoice: true,
    waitsForYes: false,
    asksAloud: false,
    url: '/console/bookings/b-1',
    cannotComeUrl: '/console/bookings/b-1/pass-doctors',
};

export const baby: ConsoleBookingRow = {
    ...visit,
    patientName: null,
    patientAge: 0,
    patientSex: null,
    startsAt: '2027-01-17T03:15:00Z',
    endsAt: '2027-01-17T03:30:00Z',
    mode: 'audio',
    label: 'follow_up',
    hasForm: false,
    hasVoice: false,
    url: '/console/bookings/b-2',
    cannotComeUrl: null,
};

/** From a colleague, and the patient has not agreed to this doctor yet. */
export const passed: ConsoleBookingRow = {
    ...visit,
    patientName: 'মোছাম্মৎ',
    patientSex: null,
    hasForm: false,
    hasVoice: false,
    waitsForYes: true,
    url: null,
    cannotComeUrl: '/console/bookings/b-3/pass-doctors',
};

/** Booked beside a health worker, without a code read out: the doctor may ask for the yes in the call. */
export const helped: ConsoleBookingRow = {
    ...passed,
    asksAloud: true,
    cannotComeUrl: null,
};

export function doctorDay(
    rows: ConsoleBookingRow[],
    next: string | null = null,
): ConsoleBookingsPage {
    return {
        day: '2027-01-17',
        isApproved: true,
        officePhone: null,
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

export const onePatient: ConsoleBookingPage = {
    booking: visit,
    questions: [
        {
            id: 'wrong',
            type: 'long_text',
            labelBn: 'কী সমস্যা?',
            labelEn: 'What is wrong?',
            required: true,
            options: [],
        },
        {
            id: 'since',
            type: 'choice',
            labelBn: 'কত দিন ধরে?',
            labelEn: 'Since when?',
            required: false,
            options: [
                { id: 'days', labelBn: 'কয়েক দিন', labelEn: 'A few days' },
                { id: 'weeks', labelBn: 'কয়েক সপ্তাহ', labelEn: 'Some weeks' },
            ],
        },
        {
            id: 'medicine',
            type: 'text',
            labelBn: 'কী ওষুধ খান?',
            labelEn: 'Which medicines?',
            required: false,
            options: [],
        },
    ],
    answers: [
        { question: 'wrong', answer: 'সোমবার থেকে জ্বর আর কাশি।\nরাতে বাড়ে।' },
        { question: 'since', answer: 'days' },
    ],
    voice: {
        url: '/console/voice-notes/f-1?signature=x',
        seconds: 65,
        recordedAt: '2027-01-16T12:00:00Z',
    },
    ai: {
        state: 'ready',
        changed: false,
        practice: true,
        lines: [
            {
                section: 'complaint',
                text: 'জ্বর আর কাশি, রাতে বাড়ে।',
                sure: 'high',
                sources: [{ type: 'form_field', question: 'wrong' }],
            },
            {
                section: 'other',
                text: 'বুকে ব্যথা নেই।',
                sure: 'low',
                sources: [],
            },
        ],
        voice: [
            {
                section: 'summary',
                text: 'রাতে কাশি বেশি হয়।',
                sure: 'medium',
                sources: [{ type: 'voice_note', question: null }],
            },
        ],
        minutesBefore: null,
    },
    referral: null,
    patientCanWrite: true,
    listUrl: '/console/bookings?day=2027-01-17',
    callUrl: '/console/consults/c1/call',
    recordingUrl: null,
    note: null,
};

const colleague = (name: string, bmdcNumber: string) => ({
    name,
    title: 'ডা.',
    photoSmallUrl: null,
    bmdcNumber,
});

/** "The doctor cannot come" for the doctor of the booking: one costs the same, one less, one more. */
export const cannotCome: CannotComePage = {
    booking: {
        startsAt: visit.startsAt,
        endsAt: visit.endsAt,
        mode: 'video',
        number: null,
        patientName: visit.patientName,
    },
    doctor: null,
    version: 'W/"v7"',
    onceKey: '01945f3e-0000-7000-8000-000000000001',
    actUrl: '/console/bookings/b-1/cannot-come',
    backUrl: '/console/bookings',
    closed: null,
    offer: null,
    pass: {
        isOpen: true,
        doctors: [
            {
                slotId: 's-same',
                doctor: colleague('ফারহানা হক', 'A-11111'),
                feeTaka: 500,
                differenceTaka: 0,
            },
            {
                slotId: 's-less',
                doctor: colleague('কামরুল হাসান', 'A-22222'),
                feeTaka: 400,
                differenceTaka: -100,
            },
            {
                slotId: 's-more',
                doctor: colleague('মোহাম্মদ আনিসুর রহমান খান চৌধুরী', 'A-33333'),
                feeTaka: 800,
                differenceTaka: 300,
            },
        ],
        nextUrl: '/console/bookings/b-1/pass-doctors?after=d-3',
    },
    times: {
        day: '2027-01-18',
        days: [
            { day: '2027-01-17', free: 0 },
            { day: '2027-01-18', free: 1 },
        ],
        times: [
            {
                id: 't-1',
                startsAt: '2027-01-18T04:00:00Z',
                endsAt: '2027-01-18T04:15:00Z',
                modes: ['video'],
            },
        ],
    },
};

/** A dearer doctor was offered: the page waits for the patient. */
export const waiting: CannotComePage = {
    ...cannotCome,
    offer: {
        doctor: cannotCome.pass!.doctors[2].doctor,
        differenceTaka: 300,
        until: '2027-01-16T08:10:00Z',
    },
};

/** Nobody is free then, and the doctor has no other time. */
export const nobodyFree: CannotComePage = {
    ...cannotCome,
    pass: { isOpen: true, doctors: [], nextUrl: null },
    times: { day: '2027-01-18', days: [], times: [] },
};

export const closedFor = (
    closed: NonNullable<CannotComePage['closed']>,
): CannotComePage => ({
    ...cannotCome,
    closed,
    actUrl: null,
    pass: null,
    times: null,
});
