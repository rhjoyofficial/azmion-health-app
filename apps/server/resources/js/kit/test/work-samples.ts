// What the server gives the workspace, for the tests of the page and of its parts.
import { doctorPage } from '@/kit/call/samples';
import { writtenPage } from '@/pages/console/consults/samples';
import type {
    WorkHistory,
    WorkNotes,
    WorkPage,
    WorkReferral,
    WorkReferralTargets,
    WorkShelf,
    WorkAi,
    WorkAiItem,
    WorkAiMedicine,
} from '@/types/work-pages';

export const noNotes: WorkNotes = {
    version: null,
    versionNo: null,
    subjective: '',
    objective: '',
    assessment: '',
    plan: '',
    signedAt: null,
    closedUnsignedAt: null,
    reason: null,
    savedAt: null,
    mayWrite: true,
    mayCorrect: false,
    older: [],
};

export const signedNotes: WorkNotes = {
    ...noNotes,
    version: 'n2',
    versionNo: 2,
    subjective: 'Fever for three days',
    plan: 'Rest and water',
    signedAt: '2027-01-15T07:00:00Z',
    reason: 'The days were wrong',
    savedAt: '2027-01-15T07:00:00Z',
    mayWrite: false,
    mayCorrect: true,
    older: [
        {
            versionNo: 1,
            subjective: 'Fever for two days',
            objective: '',
            assessment: '',
            plan: 'Rest and water',
            signedAt: '2027-01-15T06:30:00Z',
            closedUnsignedAt: null,
            reason: null,
        },
    ],
};

export const referral: WorkReferral = {
    url: '/console/consults/c1/referral',
    kinds: ['referral', 'second_opinion'],
    validDays: 30,
    reasonMin: 10,
    reasonMax: 2000,
};

export const referralTargets: WorkReferralTargets = {
    specialities: [
        { id: 's1', name: 'Cardiology' },
        { id: 's2', name: 'Medicine' },
    ],
    doctors: {
        data: [
            {
                id: 'd1',
                name: 'Dr. Kamal Uddin',
                line: 'MBBS, FCPS (Medicine)',
                specialities: ['Cardiology'],
            },
        ],
        nextCursor: null,
    },
};

export const workPage: WorkPage = {
    consult: {
        id: 'c1',
        status: 'in_progress',
        mode: 'video',
        label: 'first',
        closedForDoctor: false,
        patient: { name: 'Rahima Begum', age: 36, sex: 'female' },
        reasonMinChars: 10,
        referral: null,
        urls: {
            history: '/console/consults/c1/history',
            emergency: null,
            incident: '/console/incidents/new?consult=c1',
            notes: '/console/consults/c1/notes',
            correct: '/console/consults/c1/notes/correct',
            back: '/console/bookings/b1',
            templates: '/console/templates',
            favourites: '/console/favourites',
            ai: null,
        },
    },
    call: doctorPage,
    writing: writtenPage,
    notes: noNotes,
};

export const history: WorkHistory = {
    profile: {
        name: 'Rahima Begum',
        age: 36,
        sex: 'female',
        bloodGroup: 'B+',
        allergies: [{ words: 'Penicillin', severity: null, reaction: 'Rash' }],
        conditions: [],
    },
    form: { questions: [], answers: [], voice: null },
    running: [{ name: 'PARATEST', number: 'RX-26-000001' }],
    prescriptions: {
        data: [
            {
                id: 'p1',
                number: 'RX-26-000001',
                on: '2026-12-01',
                doctor: 'Dr. Karim Uddin',
                diagnosis: 'Fever',
                medicines: ['PARATEST'],
            },
        ],
        nextCursor: 'next',
    },
    notes: { data: [], nextCursor: null },
    papers: {
        data: [
            { id: 'v1', kind: 'report', title: 'Blood test', on: '2026-11-02' },
        ],
        nextCursor: null,
    },
};

export const shelf: WorkShelf = {
    templates: [
        { id: 't1', kind: 'prescription', name: 'Fever', uses: 3 },
        { id: 't2', kind: 'note', name: 'Check-up', uses: 0 },
    ],
    favourites: [
        {
            id: 'f1',
            name: 'PARATEST',
            medicine: {
                id: 'm1',
                name: 'PARATEST',
                contents: [{ id: 'i1', name: 'paracetamol' }],
                strength: '500 mg',
                form: 'tablet',
                maker: null,
                never: false,
                looksLike: [],
            },
            marks: '1-0-1',
            food: 'after_food',
            foodMinutes: null,
            days: 5,
            ownWords: null,
        },
        {
            id: 'f2',
            name: 'OLDTEST',
            medicine: null,
            marks: null,
            food: null,
            foodMinutes: null,
            days: null,
            ownWords: null,
        },
    ],
};

const proposal = {
    version: 'v1',
    sure: 'high',
    flags: [],
    decision: null,
    medicine: null,
    lines: [{ speaker: 'doctor', atMs: 61_000, text: 'As it was said' }],
} satisfies Partial<WorkAiItem>;

const heard = {
    strength: null,
    dose: null,
    times: null,
    days: null,
    byDoctor: true,
    unclear: [],
    says: [],
    hit: null,
} satisfies Partial<WorkAiMedicine>;

/** What the AI proposes after a call: one of each kind of line. */
export const workAi: WorkAi = {
    state: 'ready',
    practice: true,
    mayDecide: true,
    missingMinutes: 4,
    notHeard: ['allergies'],
    drafts: {
        soap: {
            id: 'd-soap',
            state: 'ready',
            againLeft: 3,
            items: [
                {
                    ...proposal,
                    id: 'i1',
                    section: 'subjective',
                    text: 'Pain under the ribs',
                },
            ],
        },
        prescription: {
            id: 'd-prescription',
            state: 'ready',
            againLeft: 0,
            items: [
                {
                    ...proposal,
                    id: 'i2',
                    section: 'rx_item',
                    text: 'Sample Parax',
                    flags: ['warning'],
                    medicine: {
                        ...heard,
                        heardName: 'Sample Parax',
                        days: 5,
                        unclear: ['dose'],
                        hit: {
                            id: 'm1',
                            name: 'SAMPLE PARAX',
                            contents: [{ id: 'g1', name: 'paracetamol' }],
                            strength: '500 mg',
                            form: 'Tablet',
                            maker: null,
                            never: false,
                            looksLike: [],
                        },
                    },
                },
                {
                    ...proposal,
                    id: 'i3',
                    section: 'rx_item',
                    text: 'Sample Nobody',
                    sure: 'low',
                    flags: ['not_in_list', 'warning'],
                    medicine: {
                        ...heard,
                        heardName: 'Sample Nobody',
                        byDoctor: false,
                        says: [{ bn: 'সাবধান', en: 'Take care' }],
                    },
                    lines: [
                        {
                            speaker: 'patient',
                            atMs: 70_000,
                            text: 'I want Sample Nobody',
                        },
                    ],
                },
                {
                    ...proposal,
                    id: 'i4',
                    section: 'not_to_take',
                    text: 'Sample Stop',
                    flags: ['warning'],
                    lines: [
                        {
                            speaker: 'doctor',
                            atMs: 80_000,
                            text: 'Sample Stop ar khaben na',
                        },
                    ],
                },
            ],
        },
        care_plan: {
            id: 'd-care_plan',
            state: 'ready',
            againLeft: 3,
            items: [
                {
                    ...proposal,
                    id: 'i5',
                    section: 'follow_up',
                    text: '[?] দিন পর আসবেন',
                    flags: ['warning'],
                },
            ],
        },
    },
    urls: {
        transcript: '/console/consults/c1/work/ai/transcript',
        recording: '/console/consults/c1/recording',
    },
};
