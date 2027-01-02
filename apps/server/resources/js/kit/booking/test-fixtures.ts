// What the server sends for the steps after a time was picked (types/booking-pages.d.ts), for tests and the gallery.
import type {
    BookingStepsPage,
    ConsentStep,
    IntakeStep,
    VoiceStep,
} from '@/types/booking-pages';

export const PAGE = '/app/people/p1/bookings/b1';
export const PAY = `${PAGE}/pay`;

export const intakeStep: IntakeStep = {
    questions: [
        {
            id: 'problem',
            type: 'long_text',
            labelBn: 'কী সমস্যা হচ্ছে?',
            labelEn: 'What is wrong?',
            required: true,
            options: [],
        },
        {
            id: 'since',
            type: 'choice',
            labelBn: 'কবে থেকে?',
            labelEn: 'Since when?',
            required: false,
            options: [
                { id: 'today', labelBn: 'আজ থেকে', labelEn: 'Since today' },
                { id: 'days', labelBn: 'কয়েক দিন', labelEn: 'A few days' },
            ],
        },
        {
            id: 'medicines',
            type: 'long_text',
            labelBn: 'এখন কী কী ওষুধ খাচ্ছেন?',
            labelEn: 'Which medicines do you take now?',
            required: false,
            options: [],
        },
    ],
    answers: [],
    version: null,
    saveUrl: `${PAGE}/intake`,
    earlier: null,
};

export const voiceStep: VoiceStep = {
    note: null,
    maxSeconds: 120,
    maxMb: 3,
    uploadUrl: `${PAGE}/voice-note`,
    removeUrl: null,
    earlierGone: false,
};

export const consentStep: ConsentStep = {
    state: 'due',
    text: {
        version: 1,
        locale: 'en',
        title: 'Consent to a consult by video or phone',
        body: 'A doctor sees or hears you from far away.\n\nA doctor cannot examine you by hand. In an emergency call 999.',
    },
    giveUrl: `${PAGE}/consent`,
};

export const stepsPage: BookingStepsPage = {
    barName: null,
    booking: {
        number: 'BK-000123',
        doctor: {
            name: 'Ayesha Siddiqua',
            title: 'Dr.',
            photoSmallUrl: null,
            bmdcNumber: 'SAMPLE-1',
            speciality: 'Medicine',
        },
        startsAt: '2027-01-17T03:00:00Z',
        endsAt: '2027-01-17T03:30:00Z',
        mode: 'video',
        label: 'first',
        status: 'pending_payment',
        feeTaka: 500,
    },
    payBy: '2027-01-15T06:10:00Z',
    checkedUntil: null,
    serverNow: '2027-01-15T06:00:00.000Z',
    readers: null,
    intake: intakeStep,
    voice: voiceStep,
    formClosed: null,
    rules: {
        fullRefundHours: 24,
        lateRefundBp: 5000,
        lastHours: 6,
        maxMoves: 2,
        line: null,
    },
    consent: consentStep,
    pay: { kind: 'redirect', url: PAY },
    cancel: {
        url: `${PAGE}/cancel`,
        shareBp: null,
        shareTaka: null,
        dueTaka: 0,
        asksRefundTo: false,
        paidBy: null,
    },
    timesUrl: '/app/people/p1/book/doctors/d1',
    emergencyUrl: '/app/people/p1/emergency',
};
