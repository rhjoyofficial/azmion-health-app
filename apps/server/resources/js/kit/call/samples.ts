// The page of a call as the server gives it, for the tests of both pages.
import type { CallForDoctor, CallPage, CallState } from '@/types/calls-pages';

export const OPENS = '2027-01-15T06:50:00Z';

export const waitingState: CallState = {
    now: '2027-01-15T06:55:00Z',
    status: 'waiting',
    isOver: false,
    room: null,
    doctorId: 'd1',
    waitsFor: 'doctor',
    people: [],
    me: null,
    ring: null,
    held: null,
    recording: null,
    aiListens: false,
    consentTalk: null,
    doctor: null,
};

export const forDoctor: CallForDoctor = {
    passOffered: false,
    consentDue: false,
    byVoice: false,
    mayBeginWithout: false,
    endAsks: false,
    question: null,
    canCallAgain: false,
    callsWithoutAnswer: 0,
    adultMissing: false,
    outcome: null,
    checklist: [
        { key: 'said_name_degree', state: 'open' },
        { key: 'confirmed_age_identity', state: 'open' },
    ],
};

/** Both are in the room, and they talk. */
export const talkingState: CallState = {
    ...waitingState,
    now: '2027-01-15T07:05:00Z',
    status: 'in_progress',
    waitsFor: null,
    room: {
        id: 'room-1',
        startedAt: '2027-01-15T07:00:00Z',
        hearsSince: '2027-01-15T07:00:02Z',
        endsAt: '2027-01-15T09:00:00Z',
    },
    people: [
        {
            place: 'p-doctor',
            role: 'doctor',
            name: 'Farhana Haque',
            isMe: false,
        },
        {
            place: 'p-patient',
            role: 'patient',
            name: 'Rahima Begum',
            isMe: true,
        },
    ],
};

const base = '/app/people/p1/consults/c1/call';

export const patientPage: CallPage = {
    consult: {
        id: 'c1',
        mode: 'video',
        startsAt: '2027-01-15T07:00:00Z',
        opensAt: OPENS,
        isInstant: false,
    },
    role: 'patient',
    isPatientSide: true,
    doctor: {
        name: 'Farhana Haque',
        title: 'Dr.',
        photoSmallUrl: null,
        bmdcNumber: 'SAMPLE-0001',
    },
    patient: { name: 'Rahima Begum', age: null, sex: null },
    media: {
        lines: 540,
        kbps: 900,
        reconnectSeconds: 20,
        maxPeople: 6,
        startsWithPicture: true,
    },
    enoughMinutes: null,
    channel: 'consults.c1',
    urls: {
        token: `${base}/token`,
        state: `${base}/state`,
        tried: `${base}/tried`,
        published: `${base}/published`,
        leave: `${base}/leave`,
        numbers: `${base}/numbers`,
        messages: `${base}/messages`,
        papers: `${base}/papers`,
        ringAnswer: `${base}/ring/answer`,
        ringDecline: `${base}/ring/decline`,
        invitations: null,
        start: null,
        ring: null,
        end: null,
        checklist: null,
        enough: null,
        callAgain: null,
        spokenConsent: null,
        withoutRecording: null,
        takeConsentBack: `${base}/consent/take-back`,
        prescription: null,
        back: '/app/people/p1/bookings/b1',
    },
    state: waitingState,
};

const room = '/console/consults/c1/call';

export const doctorPage: CallPage = {
    ...patientPage,
    role: 'doctor',
    isPatientSide: false,
    patient: { name: 'Rahima Begum', age: 36, sex: 'female' },
    enoughMinutes: 5,
    urls: {
        ...patientPage.urls,
        token: `${room}/token`,
        state: `${room}/state`,
        tried: `${room}/tried`,
        published: `${room}/published`,
        leave: `${room}/leave`,
        messages: `${room}/messages`,
        papers: `${room}/papers`,
        ringAnswer: null,
        ringDecline: null,
        start: `${room}/start`,
        ring: `${room}/ring`,
        end: `${room}/end`,
        checklist: `${room}/checklist`,
        enough: `${room}/enough`,
        callAgain: `${room}/call-again`,
        spokenConsent: `${room}/spoken-consent`,
        withoutRecording: `${room}/without-recording`,
        takeConsentBack: `${room}/consent/take-back`,
        prescription: '/console/consults/c1/prescription',
        back: '/console/bookings/b1',
    },
    state: { ...waitingState, waitsFor: 'patient', doctor: forDoctor },
};

/** What the panels beside a call are answered: nothing stands there yet. Null: the address is not theirs. */
export function besideAnswer(url: string) {
    if (url.split('?')[0].endsWith('/messages')) {
        return {
            ok: true,
            status: 200,
            data: {
                messages: [],
                isOpen: true,
                hasMore: false,
                takenOver: null,
            },
        };
    }

    if (url.endsWith('/invitations')) {
        return {
            ok: true,
            status: 200,
            data: { invitations: [], codeMinutes: 30 },
        };
    }

    return url.endsWith('/papers')
        ? { ok: true, status: 200, data: { papers: [], isOpen: true } }
        : null;
}
