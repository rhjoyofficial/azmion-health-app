// Invented rows for the tests and pictures of the doctor's pages. No real person stands here.
import type {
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
    url: '/console/bookings/b-1',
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
    patientCanWrite: true,
    listUrl: '/console/bookings?day=2027-01-17',
    callUrl: '/console/consults/c1/call',
};
