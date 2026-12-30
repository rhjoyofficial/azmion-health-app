// Rows for the tests of the office's pages about calls.
import type {
    OfficeConsultPage,
    OfficeConsultRow,
    OfficeConsultsPage,
    OfficeWaitingConsult,
} from '@/types/consults-office-pages';

export const consultRow: OfficeConsultRow = {
    number: 'BK-2701-000123',
    doctorName: 'Dr. Farhana Haque',
    startsAt: '2027-01-15T07:00:00Z',
    status: 'ended',
    rooms: 2,
    togetherSeconds: 750,
    breaks: 1,
    hasTried: true,
    quality: 'poor',
    waitsForOffice: true,
    url: '/admin/consults/c1/call',
};

export const consultsPage = (data: OfficeConsultRow[]): OfficeConsultsPage => ({
    consults: {
        data,
        meta: { limit: 25, has_more: false, next_cursor: null },
        links: { next: null },
    },
    waitingUrl: '/admin/consults/waiting',
});

export const consultPage: OfficeConsultPage = {
    number: 'BK-2701-000123',
    doctorName: 'Dr. Farhana Haque',
    startsAt: '2027-01-15T07:00:00Z',
    status: 'ended',
    startedAt: '2027-01-15T07:01:00Z',
    endedAt: '2027-01-15T07:20:00Z',
    togetherSeconds: 750,
    outcome: null,
    waitsForOffice: true,
    summary: {
        kbps: 600,
        lost: 10,
        delayMs: 90,
        quality: 'good',
        breaks: 1,
        soundOnlySeconds: 60,
        worstMinute: '2027-01-15T07:09:00Z',
        worstQuality: 'poor',
    },
    rooms: [
        {
            attempt: 1,
            openedAt: '2027-01-15T06:55:00Z',
            gateOpenedAt: '2027-01-15T07:01:00Z',
            endedAt: '2027-01-15T07:20:00Z',
            endReason: 'doctor_dropped',
            togetherSeconds: 750,
            people: [
                {
                    role: 'doctor',
                    joinedAt: '2027-01-15T06:58:00Z',
                    leftAt: '2027-01-15T07:15:00Z',
                    isReplaced: false,
                    triedAt: null,
                    triedReason: null,
                },
                {
                    role: 'doctor',
                    joinedAt: '2027-01-15T06:56:00Z',
                    leftAt: '2027-01-15T06:57:00Z',
                    isReplaced: true,
                    triedAt: null,
                    triedReason: null,
                },
                {
                    role: 'patient',
                    joinedAt: null,
                    leftAt: null,
                    isReplaced: false,
                    triedAt: '2027-01-15T06:59:00Z',
                    triedReason: 'no_microphone',
                },
            ],
            breaks: [
                { party: 'doctor', at: '2027-01-15T07:15:00Z', backAt: null },
            ],
        },
    ],
    holes: [{ from: '2027-01-15T07:16:00Z', until: null }],
    minutes: [
        {
            minute: '2027-01-15T07:09:00Z',
            role: 'patient',
            kbps: 90,
            lost: 220,
            delayMs: null,
            quality: 'poor',
            hasPicture: false,
        },
    ],
};

export const waitingRow: OfficeWaitingConsult = {
    id: 'c1',
    why: 'ended',
    number: 'BK-2701-000123',
    doctorName: 'Dr. Farhana Haque',
    since: '2027-01-15T07:20:00Z',
    isLate: true,
    togetherSeconds: 180,
    statement: {
        isEnough: false,
        note: 'The line broke.',
        at: '2027-01-15T07:40:00Z',
    },
    answerUrl: '/admin/consults/c1/enough',
    bookingUrl: '/admin/bookings/b1',
    callUrl: '/admin/consults/c1/call',
};
