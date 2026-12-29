// Props of the schedule screens (types/doctors-pages.d.ts) for component and browser tests. Today is Friday 15 January
// 2027; the doctor works on Sundays (7) in two blocks and on Tuesdays (2). Invented sample data.
// Not in kit/test: the ui-kit page shows them too, and no-raw-colours keeps kit/test out of what a page may import.
import type {
    KeptConsult,
    PlanBlock,
    PlanException,
    SchedulePageProps,
    WeeklyPlan,
} from '@/types/doctors-pages';

export const GP = {
    id: '0199a000-0000-7000-8000-000000000001',
    name: { bn: 'জেনারেল ফিজিশিয়ান', en: 'General physician' },
    isActive: true,
};

export const CARDIOLOGY = {
    id: '0199a000-0000-7000-8000-000000000002',
    name: { bn: 'হৃদরোগ', en: 'Cardiology' },
    isActive: true,
};

export function planBlock(change: Partial<PlanBlock> = {}): PlanBlock {
    return {
        weekday: 7,
        start: '09:00',
        end: '11:00',
        slotMinutes: 15,
        modes: ['video', 'audio'],
        specialityId: null,
        validFrom: '2027-01-01',
        validTo: null,
        ...change,
    };
}

export function planException(
    change: Partial<PlanException> = {},
): PlanException {
    return {
        id: 'e1',
        kind: 'leave',
        startsAt: '2027-01-19T18:00:00Z',
        endsAt: '2027-01-21T18:00:00Z',
        note: 'Family visit',
        slotMinutes: null,
        modes: null,
        specialityId: null,
        removeUrl: '/console/schedule/exceptions/e1',
        ...change,
    };
}

export const KEPT: KeptConsult[] = [
    {
        startsAt: '2027-01-17T03:00:00Z',
        endsAt: '2027-01-17T03:15:00Z',
        status: 'booked',
        cannotCome: false,
    },
    {
        startsAt: '2027-01-17T03:15:00Z',
        endsAt: '2027-01-17T03:30:00Z',
        status: 'held',
        cannotCome: false,
    },
];

export function weeklyPlan(change: Partial<WeeklyPlan> = {}): WeeklyPlan {
    return {
        version: 4,
        blocks: [
            planBlock(),
            planBlock({ start: '17:00', end: '24:00', modes: ['video'] }),
            planBlock({ weekday: 2, start: '10:00', end: '12:30' }),
        ],
        exceptions: [],
        keptConsults: [],
        specialities: [GP],
        defaultSlotMinutes: 15,
        effectiveFrom: { first: '2027-01-15', last: '2027-02-15' },
        maxBlocks: 28,
        ...change,
    };
}

export const SCHEDULE_ACTIONS: SchedulePageProps['actions'] = {
    preview: '/console/schedule/preview',
    save: '/console/schedule',
    addException: '/console/schedule/exceptions',
};

/** Every part of the screen with something in it. */
export function fullPlan(): WeeklyPlan {
    return weeklyPlan({
        blocks: [
            ...weeklyPlan().blocks,
            planBlock({ weekday: 6, specialityId: CARDIOLOGY.id }),
            planBlock({ weekday: 4, validFrom: '2027-02-01' }),
        ],
        specialities: [GP, CARDIOLOGY],
        keptConsults: KEPT,
        exceptions: [
            planException(),
            planException({
                id: 'e2',
                kind: 'extra_hours',
                startsAt: '2027-01-22T04:00:00Z',
                endsAt: '2027-01-22T06:00:00Z',
                note: null,
                slotMinutes: 20,
                modes: ['audio'],
            }),
            planException({
                id: 'e3',
                kind: 'blocked',
                startsAt: '2027-01-23T04:00:00Z',
                endsAt: '2027-01-24T06:00:00Z',
                note: null,
                removeUrl: null,
            }),
        ],
    });
}
