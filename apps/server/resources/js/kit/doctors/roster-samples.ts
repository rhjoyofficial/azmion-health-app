// The example week the tests of DC-18, AD-14 and the duty tab of AD-12 share.
import type {
    RosterPageProps,
    RosterShift,
    ShiftFacts,
    ShiftsPageProps,
} from '@/types/doctors-pages';

export const night: ShiftFacts = {
    id: 's-night',
    kind: 'instant_gp',
    speciality: null,
    startsAt: '2027-01-15T20:00:00+06:00',
    endsAt: '2027-01-16T08:00:00+06:00',
    status: 'planned',
};

export const heart: ShiftFacts = {
    id: 's-heart',
    kind: 'speciality',
    speciality: { bn: 'হৃদরোগ', en: 'Cardiology' },
    startsAt: '2027-01-15T10:00:00+06:00',
    endsAt: '2027-01-15T14:00:00+06:00',
    status: 'active',
};

const week = {
    monday: '2027-01-11',
    previousUrl: '/x?week=2027-01-04',
    nextUrl: '/x?week=2027-01-18',
};

export const shiftsPage: ShiftsPageProps = {
    consentDueUrl: null,
    week,
    duty: {
        isOnShift: true,
        shiftEndsAt: heart.endsAt,
        availability: 'available',
        blockedBy: null,
        setUrl: '/console/duty/status',
    },
    shifts: [
        {
            shift: heart,
            myRole: 'duty_doctor',
            supervisorName: 'Dr. Salma Begum',
            swapRequest: null,
            requestSwapUrl: null,
        },
        {
            shift: night,
            myRole: 'supervisor',
            supervisorName: null,
            swapRequest: null,
            requestSwapUrl: null,
        },
    ],
    swapAsks: [],
    colleagues: [],
    supervised: [
        {
            shift: night,
            version: 'W/"7"',
            seats: [
                {
                    memberId: 'm-1',
                    doctorName: 'Dr. Karim Uddin',
                    role: 'supervisor',
                    removeUrl: null,
                },
                {
                    memberId: 'm-2',
                    doctorName: 'Dr. Nadia Rahman',
                    role: 'duty_doctor',
                    removeUrl: '/console/shifts/s-night/members/m-2',
                },
            ],
            addMemberUrl: '/console/shifts/s-night/members',
        },
    ],
    seatChoices: [
        { doctorId: 'd-3', name: 'Dr. Rafi Khan', roles: ['duty_doctor'] },
    ],
    swapDecisions: [],
};

export const published: RosterShift = {
    shift: night,
    version: 'W/"7"',
    isPublished: true,
    seats: [
        {
            memberId: 'm-1',
            doctorName: 'Dr. Karim Uddin',
            role: 'supervisor',
            removeUrl: null,
        },
        {
            memberId: 'm-2',
            doctorName: 'Dr. Nadia Rahman',
            role: 'duty_doctor',
            removeUrl: '/admin/roster/shifts/s-night/members/m-2',
        },
    ],
    freeTimesRemoved: [],
    actions: {
        save: '/admin/roster/shifts/s-night',
        remove: null,
        addMember: '/admin/roster/shifts/s-night/members',
        publish: null,
        cancel: '/admin/roster/shifts/s-night/cancel',
    },
};

export const draft: RosterShift = {
    shift: {
        ...night,
        id: 's-draft',
        startsAt: '2027-01-16T20:00:00+06:00',
        endsAt: '2027-01-17T08:00:00+06:00',
    },
    version: 'W/"3"',
    isPublished: false,
    seats: published.seats.map((seat) => ({
        ...seat,
        memberId: `${seat.memberId}-draft`,
        removeUrl: `/admin/roster/shifts/s-draft/members/${seat.memberId}-draft`,
    })),
    freeTimesRemoved: [{ doctorName: 'Dr. Nadia Rahman', count: 4 }],
    actions: {
        save: '/admin/roster/shifts/s-draft',
        remove: '/admin/roster/shifts/s-draft',
        addMember: '/admin/roster/shifts/s-draft/members',
        publish: '/admin/roster/shifts/s-draft/publish',
        cancel: null,
    },
};

export const emptyDraft: RosterShift = {
    ...draft,
    shift: {
        ...heart,
        id: 's-empty',
        status: 'planned',
        startsAt: '2027-01-17T10:00:00+06:00',
        endsAt: '2027-01-17T14:00:00+06:00',
    },
    version: 'W/"1"',
    seats: [],
    freeTimesRemoved: [],
};

export const rosterPage: RosterPageProps = {
    week,
    tab: 'week',
    shifts: [published, draft, emptyDraft],
    seatChoices: [
        { doctorId: 'd-2', name: 'Dr. Nadia Rahman', roles: ['duty_doctor'] },
        {
            doctorId: 'd-4',
            name: 'Dr. Salma Begum',
            roles: ['duty_doctor', 'supervisor'],
        },
    ],
    specialities: [{ id: 'sp-1', name: { bn: 'হৃদরোগ', en: 'Cardiology' } }],
    maxHours: 12,
    leftOut: null,
    swapRequests: [],
    actions: {
        createShift: '/admin/roster/shifts',
        copyWeek: '/admin/roster/copy-week',
    },
};
