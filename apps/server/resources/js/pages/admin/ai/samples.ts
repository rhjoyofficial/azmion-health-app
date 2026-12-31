import type { AdminAiChangesPage, AdminAiPage } from '@/types/ai-pages';

export const aiOffice: AdminAiPage = {
    month: '2027-01',
    previousUrl: '/admin/ai?month=2026-12',
    nextUrl: null,
    usage: [
        { capability: 'doctor.brief', jobs: 120, failed: 3, costTaka: 1450 },
        { capability: 'evaluation', jobs: 2, failed: 0, costTaka: 1 },
    ],
    state: {
        isThere: true,
        isPractice: true,
        mayAnswer: true,
        stopped: [],
        today: [
            {
                capability: 'doctor.brief',
                spentTaka: 245,
                budgetTaka: 245,
                isReached: true,
            },
            {
                capability: 'doctor.voice_note_summary',
                spentTaka: 0,
                budgetTaka: 245,
                isReached: false,
            },
        ],
        lastTest: { status: 'succeeded', at: '2027-01-15T06:00:00Z' },
    },
    switches: [
        {
            key: 'doctor.brief',
            label: 'Brief before the consult',
            isOn: true,
            url: '/admin/settings/doctor.brief',
        },
        {
            key: 'doctor.voice_note_summary',
            label: 'Summary of the recording',
            isOn: false,
            url: null,
        },
        {
            key: 'ai.vendor_mode',
            label: 'Which AI may answer',
            isOn: null,
            url: '/admin/settings/ai.vendor_mode',
        },
    ],
    changesUrl: '/admin/ai/changes',
    testUrl: '/admin/ai/test',
};

export const aiChanges: AdminAiChangesPage = {
    month: '2027-01',
    previousUrl: '/admin/ai/changes?month=2026-12',
    nextUrl: null,
    rows: [
        {
            doctorName: 'Farhana Haque',
            kind: 'soap',
            drafts: 20,
            kept: 61,
            edited: 12,
            removed: 7,
            added: 9,
        },
    ],
    moreUrl: '/admin/ai/changes?month=2027-01&after=d1',
};
