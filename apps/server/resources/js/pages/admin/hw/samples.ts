// Made-up states of the page of a health worker, for its tests alone (plan-WP-24, part 24c).
import type { HelpPageProps } from '@/types/assist-pages';

export const look: HelpPageProps = {
    step: 'look',
    lookup: null,
    people: [],
    sessions: [],
    ended: { rows: [], newerUrl: null, olderUrl: null },
    form: null,
    register: null,
    family: null,
    problem: null,
    codeMinutes: 5,
    actions: {
        lookUp: '/hw/lookup',
        sendCode: '/hw/sessions',
        checkCode: '/hw/sessions/verify',
        pick: '/hw/sessions/person',
        startOver: '/hw/start-over',
        register: '/hw/patients',
        sendRegisterCode: '/hw/patients/code',
        agree: '/hw/patients/verify',
        family: '/hw/patients/family',
    },
};
export const form: HelpPageProps['form'] = {
    areas: {
        districts: [{ id: 'd1', name: 'Dhaka' }],
        upazilas: [{ id: 'u1', districtId: 'd1', name: 'Savar' }],
    },
    languages: ['bn', 'en'],
    ownAccountAge: 18,
};
const person = {
    name: 'Amena Khatun',
    birthDate: '1950-05-01',
    sex: 'female',
    upazilaId: 'u1',
    preferredLanguage: 'bn',
} as const;
const text = <Key extends string>(key: Key, required: boolean) => ({
    key,
    version: 3,
    locale: 'bn' as const,
    required,
    title: `Text ${key}`,
    body: ['One paragraph.'],
    isDraft: false,
});
export const agree: HelpPageProps = {
    ...look,
    step: 'agree',
    lookup: { match: false, initials: null },
    form,
    register: {
        person,
        documents: [
            text('signup_required', true),
            text('signup_optional', false),
        ],
    },
};
const family: HelpPageProps = {
    ...agree,
    step: 'family',
    register: null,
    family: {
        person,
        holder: 'Karim Uddin',
        relationships: ['mother', 'grandparent', 'other'],
        declaration: null,
        seenBy: [],
    },
};
export const steps: Record<string, HelpPageProps> = {
    look,
    'not found': { ...look, lookup: { match: false, initials: null } },
    found: {
        ...look,
        step: 'found',
        lookup: { match: true, initials: 'R. B.' },
    },
    code: { ...look, step: 'code', lookup: { match: true, initials: 'R. B.' } },
    pick: {
        ...look,
        step: 'pick',
        lookup: { match: true, initials: 'R. B.' },
        people: [
            { id: 'p1', name: 'Rahima Begum', isHolder: true },
            { id: 'p2', name: 'Tuni', isHolder: false },
        ],
    },
    'not found, may register': {
        ...look,
        lookup: { match: false, initials: null },
        form,
    },
    agree,
    family,
    'family of a grown-up': {
        ...family,
        family: {
            seenBy: [{ id: 'm2', name: 'Selina Begum' }],
            person,
            holder: 'Karim Uddin',
            relationships: ['mother', 'grandparent', 'other'],
            declaration: text('dependant_permission', true),
        },
    },
    ended: {
        ...look,
        ended: {
            rows: [
                {
                    id: 's2',
                    initials: 'K. U.',
                    startedAt: '2027-01-10T06:00:00Z',
                    how: 'patient',
                },
                {
                    id: 's3',
                    initials: null,
                    startedAt: '2027-01-09T06:00:00Z',
                    how: 'time',
                },
            ],
            newerUrl: null,
            olderUrl: '/hw?page=2',
        },
    },
    open: {
        ...look,
        sessions: [
            {
                id: 's1',
                name: 'Karim Uddin',
                endsAt: '2027-01-15T12:00:00Z',
                url: '/hw/sessions/s1',
                endUrl: '/hw/sessions/s1/end',
            },
        ],
    },
};
