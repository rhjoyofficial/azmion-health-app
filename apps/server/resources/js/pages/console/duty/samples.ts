// Invented rows for the tests and pictures of the duty desk. No real person stands here.
import type { SharedDutyAlerts } from '@/types/auth';
import type {
    DutyDeskPage,
    DutyLinePage,
    DutyOffer,
    DutyPatient,
    LineRow,
} from '@/types/queue-pages';

export const offer: DutyOffer = {
    entryId: 'e-1',
    mode: 'video',
    enteredAt: '2027-01-15T05:50:00Z',
    expiresAt: '2027-01-15T06:00:30Z',
    acceptUrl: '/console/duty/offers/e-1/accept',
    declineUrl: '/console/duty/offers/e-1/decline',
};

/** The shared prop while one dangerous value waits. */
export const waitingValue: SharedDutyAlerts = {
    waiting: 1,
    newestAt: '2027-01-15T06:00:00Z',
    againMinutes: 15,
    isInCall: false,
};

export const patient: DutyPatient = {
    entryId: 'e-1',
    name: 'মোছাম্মৎ আনোয়ারা বেগম চৌধুরী',
    mode: 'video',
    label: 'first',
    assignedAt: '2027-01-15T06:00:10Z',
    signs: ['Chest pain', 'Hard to breathe'],
    bookingUrl: '/console/bookings/b-1',
    callUrl: null,
    finishUrl: '/console/duty/patients/e-1/finish',
};

export const desk: DutyDeskPage = {
    serverNow: '2027-01-15T06:00:00Z',
    doctorId: 'd-1',
    shiftEndsAt: '2027-01-15T11:00:00Z',
    switch: 'available',
    statusUrl: '/console/duty/status',
    waiting: 3,
    doctors: 2,
    offer: null,
    patient: null,
    boardUrl: '/console/duty/board',
    lineUrl: null,
};

export const waits: LineRow = {
    entryId: 'e-1',
    name: 'Rahima Begum',
    mode: 'video',
    state: 'waiting',
    isFirst: true,
    enteredAt: '2027-01-15T05:50:00Z',
    waitUntil: '2027-01-15T06:20:00Z',
    doctorName: null,
    assignedAt: null,
    needsPerson: true,
    offerTo: [
        { id: 'd-1', name: 'Dr. One' },
        { id: 'd-2', name: 'Dr. Two' },
    ],
    offerUrl: '/console/duty/queue/e-1/offer',
    backUrl: null,
    notTakenPlaceUrl: null,
    emergencyUrl: '/console/emergency-access/ask?place=queue_entry&place_id=e1',
    formUrl: '/console/duty/queue/e1/form',
};

export const hasDoctor: LineRow = {
    ...waits,
    entryId: 'e-2',
    name: null,
    mode: 'audio',
    state: 'assigned',
    isFirst: false,
    waitUntil: null,
    doctorName: 'Dr. Three',
    assignedAt: '2027-01-15T05:58:00Z',
    needsPerson: false,
    offerTo: [],
    offerUrl: null,
    backUrl: '/console/duty/queue/e-2/back',
    notTakenPlaceUrl: '/console/duty/queue/e-2/not-taken-place',
};

export const isAsked: LineRow = {
    ...waits,
    entryId: 'e-3',
    name: 'Karim Mia',
    state: 'offered',
    isFirst: false,
    doctorName: 'Dr. Four',
    needsPerson: false,
    offerTo: [],
    offerUrl: null,
};

export const line: DutyLinePage = {
    rows: [waits, hasDoctor, isAsked],
    nextUrl: '/console/duty/queue?cursor=c2',
    doctors: 4,
    deskUrl: '/console/duty',
};
