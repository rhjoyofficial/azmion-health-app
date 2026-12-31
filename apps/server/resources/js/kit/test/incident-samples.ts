// The incidents of the tests (AD-29).
import { pageOf } from '@/kit/test/admin';
import type { IncidentPage, IncidentsPage } from '@/types/recording-pages';

export const incidentList = (): IncidentsPage => ({
    incidents: pageOf([
        {
            id: 'i-1',
            number: 'IN-2027-000012',
            kind: 'wrong_person',
            severity: 'severe',
            state: 'reported',
            createdAt: '2027-01-15T05:00:00Z',
            investigator: null,
            isSelfClosed: false,
            url: '/admin/incidents/i-1',
        },
        {
            id: 'i-2',
            number: 'IN-2027-000011',
            kind: 'medication',
            severity: 'low',
            state: 'closed',
            createdAt: '2027-01-14T05:00:00Z',
            investigator: 'Lina Lead',
            isSelfClosed: true,
            url: '/admin/incidents/i-2',
        },
    ]),
    severities: ['near_miss', 'low', 'moderate', 'severe', 'death'],
    newUrl: '/admin/incidents/new',
});

const NONE = {
    take: null,
    note: null,
    action: null,
    close: null,
    again: null,
    raise: null,
};

export const incidentOne = (
    values: Partial<Omit<IncidentPage, 'urls'>> = {},
    urls: Partial<IncidentPage['urls']> = {},
): IncidentPage => ({
    caseId: 'i-1',
    number: 'IN-2027-000012',
    kind: 'wrong_person',
    severity: 'severe',
    state: 'reported',
    words: 'The patient got the paper of somebody else.',
    cause: null,
    actions: null,
    createdAt: '2027-01-15T05:00:00Z',
    closedAt: null,
    reporter: 'Dr. Farhana Haque',
    investigator: null,
    isMine: false,
    isSelfClosed: false,
    patient: 'Rahima Begum',
    doctor: 'Dr. Karim',
    startedAt: '2027-01-15T04:00:00Z',
    complaintNumber: 'CP-2027-000004',
    events: [
        {
            id: 'e-1',
            from: null,
            to: 'reported',
            by: 'Dr. Farhana Haque',
            at: '2027-01-15T05:00:00Z',
            note: null,
            worse: null,
        },
    ],
    worse: [],
    recording: null,
    aidsUrl: null,
    version: 'W/"v1"',
    wordsMax: 2000,
    urls: { ...NONE, ...urls },
    listUrl: '/admin/incidents',
    ...values,
});
