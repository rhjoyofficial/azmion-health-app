// Stub props of the rule data screens (group F tests): a danger-sign draft with three entries,
// typed from admin-pages.d.ts so a contract change breaks the tests first.
import type {
    RuleDataIndexPageProps,
    RuleEntryColumn,
    RuleEntryRow,
    RuleSetDiffPageProps,
    RuleSetPageProps,
    RuleSetVersionRow,
} from '@/types/admin-pages';

export const BASE = '/admin/rule-data/danger-signs';

/** A page-mode ListQuery envelope around some rows (as pageOf in kit/test/admin, which this
 * non-test file may not import: no-raw-colours keeps kit/test out of the kit scan). */
function pageOf<T>(data: T[]) {
    return {
        data,
        meta: { page: 1, limit: 20, total: data.length, last_page: 1 },
        links: { first: null, last: null, prev: null, next: null },
    };
}

export const versionRows: RuleSetVersionRow[] = [
    {
        id: 'set-3',
        versionNo: 3,
        status: 'draft',
        title: 'Winter signs',
        author: 'Rafiq Hasan',
        publisher: null,
        publishedAt: null,
        sampleMode: true,
        showUrl: `${BASE}/set-3`,
    },
    {
        id: 'set-2',
        versionNo: 2,
        status: 'in_review',
        title: 'Second list',
        author: 'Rafiq Hasan',
        publisher: null,
        publishedAt: null,
        sampleMode: true,
        showUrl: `${BASE}/set-2`,
    },
    {
        id: 'set-1',
        versionNo: 1,
        status: 'active',
        title: 'First list',
        author: 'Rafiq Hasan',
        publisher: 'Shahana Begum',
        publishedAt: '2026-12-01T10:40:00+06:00',
        sampleMode: false,
        showUrl: `${BASE}/set-1`,
    },
    {
        id: 'set-0',
        versionNo: 0,
        status: 'retired',
        title: 'Old list',
        author: 'Rafiq Hasan',
        publisher: 'Shahana Begum',
        publishedAt: '2026-11-20T11:05:00+06:00',
        sampleMode: false,
        showUrl: `${BASE}/set-0`,
    },
];

export function indexProps(
    over: Partial<RuleDataIndexPageProps> = {},
): RuleDataIndexPageProps {
    return {
        kind: 'danger_signs',
        versions: pageOf(versionRows),
        canManage: true,
        actions: { createDraft: BASE },
        ...over,
    };
}

export const columns: RuleEntryColumn[] = [
    {
        key: 'code',
        label: { en: 'Code', bn: 'কোড' },
        type: 'text',
        allowed: null,
    },
    {
        key: 'label_en',
        label: { en: 'Label (English)', bn: 'নাম (ইংরেজি)' },
        type: 'text',
        allowed: null,
    },
    {
        key: 'sort',
        label: { en: 'Position', bn: 'ক্রম' },
        type: 'number',
        allowed: null,
    },
    {
        key: 'action',
        label: { en: 'Action', bn: 'করণীয়' },
        type: 'enum',
        allowed: ['emergency_block', 'duty_doctor'],
    },
    {
        key: 'is_live',
        label: { en: 'Live', bn: 'চালু' },
        type: 'bool',
        allowed: null,
    },
];

function entry(
    id: string,
    code: string,
    label: string,
    editable: boolean,
): RuleEntryRow {
    return {
        id,
        values: {
            code,
            label_en: label,
            sort: Number(id.slice(-1)),
            action: 'emergency_block',
            is_live: true,
        },
        updateUrl: editable ? `${BASE}/set-3/entries/${id}` : null,
        deleteUrl: editable ? `${BASE}/set-3/entries/${id}` : null,
    };
}

export function entryRows(editable = true): RuleEntryRow[] {
    return [
        entry('e-1', 'chest_pain', 'Chest pain with sweating', editable),
        entry('e-2', 'no_breath', 'Cannot breathe properly', editable),
        entry('e-3', 'bleeding', 'Heavy bleeding in pregnancy', editable),
    ];
}

/** A draft the user may manage: every draft action is there. */
export function draftProps(
    over: Partial<RuleSetPageProps> = {},
): RuleSetPageProps {
    return {
        kind: 'danger_signs',
        set: {
            ...versionRows[0]!,
            changeNote: 'Adds the winter signs.',
            sendBackReason: null,
        },
        columns,
        entries: pageOf(entryRows()),
        filters: { q: null },
        canManage: true,
        write: { stepUp: true },
        actions: {
            addEntry: `${BASE}/set-3/entries`,
            reorder: `${BASE}/set-3/entries/reorder`,
            import: `${BASE}/set-3/import`,
            submit: `${BASE}/set-3/submit`,
            sendBack: null,
            publish: null,
            diff: `${BASE}/set-3/diff`,
            history: `${BASE}/set-3/history`,
            back: BASE,
        },
        ...over,
    };
}

/** A version in review: send back and publish only, entries read-only. */
export function reviewProps(
    over: Partial<RuleSetPageProps> = {},
): RuleSetPageProps {
    return draftProps({
        set: {
            ...versionRows[1]!,
            changeNote: 'Second list.',
            sendBackReason: null,
        },
        entries: pageOf(entryRows(false)),
        actions: {
            addEntry: null,
            reorder: null,
            import: null,
            submit: null,
            sendBack: `${BASE}/set-2/send-back`,
            publish: `${BASE}/set-2/publish`,
            diff: `${BASE}/set-2/diff`,
            history: `${BASE}/set-2/history`,
            back: BASE,
        },
        ...over,
    });
}

export function diffProps(
    over: Partial<RuleSetDiffPageProps> = {},
): RuleSetDiffPageProps {
    return {
        kind: 'danger_signs',
        set: versionRows[0]!,
        against: versionRows[2]!,
        added: [{ code: 'cold_baby', label_en: 'Baby is cold' }],
        removed: [{ code: 'old_sign', label_en: 'An old sign' }],
        changed: [
            {
                naturalKey: 'chest_pain',
                fields: [
                    {
                        field: 'label_en',
                        old: 'Chest pain',
                        new: 'Chest pain with sweating',
                    },
                ],
            },
        ],
        actions: { back: `${BASE}/set-3` },
        ...over,
    };
}
