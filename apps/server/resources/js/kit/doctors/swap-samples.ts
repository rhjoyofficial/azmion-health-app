// The example swap requests the tests of DC-18 and AD-14 share (group E2), on the week of roster-samples.
import type {
    OwnShift,
    ShiftDoctorChoice,
    SwapAsk,
    SwapDecisionRow,
} from '@/types/doctors-pages';
import { night } from './roster-samples';

export const mine: OwnShift = {
    shift: night,
    myRole: 'duty_doctor',
    supervisorName: 'Dr. Salma Begum',
    swapRequest: null,
    requestSwapUrl: '/console/shifts/s-night/swap-requests',
};

export const colleagues: ShiftDoctorChoice[] = [
    { doctorId: 'd-3', name: 'Dr. Rafi Khan', roles: ['duty_doctor'] },
    { doctorId: 'd-4', name: 'Dr. Tania Alam', roles: ['supervisor'] },
];

export const asked: NonNullable<OwnShift['swapRequest']> = {
    kind: 'swap',
    note: 'My exam',
    colleagueName: 'Dr. Rafi Khan',
    colleagueAnswer: 'waiting',
    status: 'open',
    decidedReason: null,
    withdrawUrl: '/console/shifts/s-night/swap-requests/r-1',
};

export const ask: SwapAsk = {
    shift: night,
    version: 'W/"3"',
    role: 'duty_doctor',
    requesterName: 'Dr. Nadia Rahman',
    kind: 'swap',
    note: 'My exam',
    answerUrl: '/console/shifts/s-night/swap-requests/r-1/answer',
};

/** Nobody is named: the decider chooses. */
export const givenUp: SwapDecisionRow = {
    id: 'r-2',
    version: 'W/"5"',
    shift: night,
    role: 'duty_doctor',
    requesterName: 'Dr. Nadia Rahman',
    requesterDoctorId: 'd-9',
    kind: 'give_up',
    note: 'I am ill',
    colleagueName: null,
    colleagueAnswer: null,
    requestedAt: '2027-01-13T09:00:00+06:00',
    needsColleague: true,
    decideUrl: '/decide/r-2',
};

/** The colleague said yes. */
export const accepted: SwapDecisionRow = {
    ...givenUp,
    id: 'r-3',
    requesterName: 'Dr. Karim Uddin',
    kind: 'swap',
    note: null,
    colleagueName: 'Dr. Rafi Khan',
    colleagueAnswer: 'accepted',
    needsColleague: false,
    decideUrl: '/decide/r-3',
};

export const waiting: SwapDecisionRow = {
    ...accepted,
    id: 'r-4',
    requesterName: 'Dr. Tania Alam',
    colleagueAnswer: 'waiting',
    decideUrl: null,
};
