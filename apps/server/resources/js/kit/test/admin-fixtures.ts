// Props of the WP-09 admin pages for `pnpm test:browser` (plan-WP-09 step 5: the screenshot rounds
// and the Chromium journeys). Every builder is typed by types/admin-pages.d.ts, so a contract change
// breaks the browser tests first. The words a server would send (setting, permission and rule column
// names) are read from the real lang/json files, never typed again here; the sample people, rows and
// numbers follow the Figma frames of page 08 Admin (evidence/wp-09/figma/frames.md).
import permissionsBn from '../../../../lang/json/permissions/bn.json';
import permissionsEn from '../../../../lang/json/permissions/en.json';
import rulesBn from '../../../../lang/json/admin_rules/bn.json';
import rulesEn from '../../../../lang/json/admin_rules/en.json';
import catalogueBn from '../../../../lang/json/settings_catalogue/bn.json';
import catalogueEn from '../../../../lang/json/settings_catalogue/en.json';
import type { AuditEntry } from '@/kit/data/audit-trail';
import type { Paginated } from '@/kit/data/list-query';
import type {
    AreaNodeProp,
    AreasPageProps,
    Bilingual,
    BrandHistoryPageProps,
    BrandPageProps,
    CmsEditPageProps,
    CmsIndexPageProps,
    CmsSlugRow,
    ContrastPair,
    RecordHistoryPageProps,
    RoleShowPageProps,
    RolePermissionRow,
    RoleRow,
    RolesIndexPageProps,
    RuleDataIndexPageProps,
    RuleEntryColumn,
    RuleEntryRow,
    RuleSetDiffPageProps,
    RuleSetKindProp,
    RuleSetPageProps,
    RuleSetVersionRow,
    SettingHistoryPageProps,
    SettingListRow,
    SettingPreview,
    SettingShowPageProps,
    SettingsIndexPageProps,
    StaffApprovalRow,
    StaffApprovalsPageProps,
    StaffIndexPageProps,
    StaffRoleOption,
    StaffRow,
    StaffShowPageProps,
} from '@/types/admin-pages';
import type { AdminHomePageProps } from '@/types/auth-pages';
import type { Locale } from '@/types/ui-kit';

// ---------------------------------------------------------------- words the server sends

const serverWords: Record<Locale, Record<string, string>> = {
    bn: { ...catalogueBn, ...permissionsBn, ...rulesBn },
    en: { ...catalogueEn, ...permissionsEn, ...rulesEn },
};

/** One server text in both languages, from the real lang/json files (a missing key fails loudly). */
export function both(key: string): Bilingual {
    const pick = (locale: Locale) => {
        const text = serverWords[locale][key];

        if (text === undefined) {
            throw new Error(`No ${locale} words for ${key}`);
        }

        return text;
    };

    return { bn: pick('bn'), en: pick('en') };
}

const settingLabel = (key: string) => both(`settings_catalogue.${key}.label`);
const groupLabel = (group: string) => both(`settings_catalogue.group.${group}`);
const permissionLabel = (key: string) => both(`permissions.${key}`);

// ---------------------------------------------------------------- the signed-in person

/** The sample logins of the shots and journeys (SampleDataTest SAMPLE_DATA_MENUS). */
export type Login = 'ADM' | 'OPS' | 'CE' | 'ML' | 'FIN';

const OWN = ['foundation.menus.read_own', 'accounts.security.manage_own'];

export const LOGINS: Record<
    Login,
    { name: string; role: Bilingual; permissions: string[] }
> = {
    ADM: {
        name: 'Rafiq Hasan',
        role: { en: 'Admin', bn: 'অ্যাডমিন' },
        permissions: [
            ...OWN,
            'admin.clinical_rules.read',
            'admin.web_pages.edit',
            'settings.edit',
            'admin.settings.read_money',
            'admin.settings.read_history',
            'foundation.roles.manage',
            'foundation.users.lock',
            'admin.areas.manage',
            'admin.brand.set',
        ],
    },
    OPS: {
        name: 'Nadia Rahman',
        role: { en: 'Operations', bn: 'অপারেশনস' },
        permissions: [
            ...OWN,
            'admin.clinical_rules.read',
            'foundation.users.lock',
            'admin.areas.manage',
        ],
    },
    CE: {
        name: 'Tania Akter',
        role: { en: 'Content editor', bn: 'কনটেন্ট এডিটর' },
        permissions: [
            ...OWN,
            'admin.clinical_rules.read',
            'admin.web_pages.edit',
            'settings.edit_content',
        ],
    },
    ML: {
        name: 'Shahana Begum',
        role: { en: 'Medical lead', bn: 'মেডিকেল লিড' },
        permissions: [
            ...OWN,
            'admin.clinical_rules.read',
            'admin.clinical_rules.manage',
            'settings.edit_clinical',
            'settings.edit_medical_lead',
        ],
    },
    FIN: {
        name: 'Kamrul Islam',
        role: { en: 'Finance', bn: 'ফাইন্যান্স' },
        permissions: [...OWN, 'admin.settings.read_money'],
    },
};

export const STEP_UP = {
    url: '/admin/step-up',
    method: 'pin' as const,
    minutes: 10,
};

/**
 * The shared props of a signed-in admin page (SharedUiProps with lead change L-1): the person,
 * their permissions (the menu filter), sample mode on (the build runs on sample data), the session
 * timer and the step-up data.
 */
export function adminShared(
    login: Login,
    {
        errors = {},
        sampleMode = true,
    }: { errors?: Record<string, string>; sampleMode?: boolean } = {},
): Record<string, unknown> {
    const who = LOGINS[login];

    return {
        auth: {
            user: {
                id: `u-${login.toLowerCase()}`,
                name: who.name,
                account_kind: 'staff',
                roles: [login],
                active_role: login,
            },
            permissions: who.permissions,
        },
        sampleMode,
        sessionTimeout: {
            idleMinutes: 30,
            warnBeforeSeconds: 120,
            keepaliveUrl: '/session/keepalive',
            signOutUrl: '/admin/sign-out',
        },
        stepUp: STEP_UP,
        problem: null,
        errors,
    };
}

// ---------------------------------------------------------------- list envelopes

/** A page-mode ListQuery envelope (the shape every admin table gets). */
export function pageOf<T>(
    data: T[],
    { page = 1, limit = 20, total = data.length } = {},
): Paginated<T> {
    return {
        data,
        meta: {
            page,
            limit,
            total,
            last_page: Math.max(1, Math.ceil(total / limit)),
        },
        links: { first: null, last: null, prev: null, next: null },
    };
}

/** A cursor-mode envelope (the record history, newest first). */
export function cursorOf<T>(data: T[]): Paginated<T> {
    return {
        data,
        meta: { limit: 20, has_more: false, next_cursor: null },
        links: {},
    };
}

// ---------------------------------------------------------------- AD-03 role home

export function homeProps(login: Login, locale: Locale): AdminHomePageProps {
    const who = LOGINS[login];

    return {
        roles: [{ code: login, name: who.role[locale] }],
        activeRole: login,
        actions: { setActiveRole: '/admin/active-role' },
        lateEmergencies: null,
    };
}

// ---------------------------------------------------------------- AD-32 / AD-33 settings

type SettingSeed = Pick<SettingListRow, 'key' | 'group' | 'type' | 'value'> &
    Partial<SettingListRow>;

function settingRow(seed: SettingSeed): SettingListRow {
    return {
        label: settingLabel(seed.key),
        canSeeValue: true,
        canEdit: true,
        canSeeHistory: true,
        sensitive: false,
        stepUpClass: 'none',
        overrideCount: 0,
        nextScheduledAt: null,
        showUrl: `/admin/settings/${seed.key}`,
        ...seed,
    };
}

const SETTING_ROWS: SettingListRow[] = [
    settingRow({
        key: 'payments.platform_fee_bp',
        group: 'payments',
        type: 'bp',
        value: 2000,
        sensitive: true,
        stepUpClass: 'money',
        overrideCount: 1,
        nextScheduledAt: '2027-01-01T00:00:00+06:00',
    }),
    settingRow({
        key: 'money.two_person_threshold_taka',
        group: 'money',
        type: 'money_taka',
        value: 2000,
        sensitive: true,
        stepUpClass: 'money',
    }),
    settingRow({
        key: 'refunds.patient_cancel_full_hours',
        group: 'refunds',
        type: 'int',
        value: 24,
        sensitive: true,
        stepUpClass: 'money',
    }),
    settingRow({
        key: 'noshow.patient_grace_minutes',
        group: 'noshow',
        type: 'int',
        value: 10,
    }),
    settingRow({
        key: 'payouts.min_withdrawal_taka',
        group: 'payouts',
        type: 'money_taka',
        value: 1000,
        sensitive: true,
        stepUpClass: 'money',
    }),
    settingRow({
        key: 'payouts.earnings_hold_days',
        group: 'payouts',
        type: 'int',
        value: 7,
        sensitive: true,
        stepUpClass: 'money',
    }),
    settingRow({
        key: 'pin.max_attempts',
        group: 'pin',
        type: 'int',
        value: 5,
        sensitive: true,
        stepUpClass: 'role',
    }),
    settingRow({
        key: 'coverage.outside_text',
        group: 'coverage',
        type: 'json',
        value: {
            bn: 'এই এলাকায় এখনও সেবা চালু হয়নি। জরুরি সাহায্য তবুও পাওয়া যাবে।',
            en: 'This area is not covered yet. Emergency help still works.',
        },
    }),
    settingRow({
        key: 'brand.name_en',
        group: 'brand',
        type: 'text',
        value: 'Dorodi',
        canEdit: false,
        stepUpClass: 'brand',
        showUrl: '/admin/brand',
    }),
];

/** Groups in the catalogue's order, only those that hold a listed row (decision 7). */
function groupsOf(rows: SettingListRow[]) {
    return [...new Set(rows.map((row) => row.group))].map((key) => ({
        key,
        label: groupLabel(key),
    }));
}

/** AD-32 as each login sees it: the server lists only what the policy lets them see. */
export function settingsIndex(
    login: Login = 'ADM',
    rows?: SettingListRow[],
): SettingsIndexPageProps {
    const seen =
        rows ??
        (login === 'CE'
            ? SETTING_ROWS.filter((row) => row.key === 'coverage.outside_text')
            : login === 'FIN'
              ? SETTING_ROWS.filter((row) => row.stepUpClass === 'money').map(
                    (row) => ({ ...row, canEdit: false }),
                )
              : SETTING_ROWS);

    return {
        settings: pageOf(seen),
        groups: groupsOf(seen),
        filters: { group: null, q: null, scope: null },
    };
}

const FEE = '/admin/settings/payments.platform_fee_bp';

/** AD-32 editor of the platform fee (bp, money step-up): one override and one scheduled change. */
export function settingShow(
    over: Partial<SettingShowPageProps> = {},
): SettingShowPageProps {
    return {
        definition: {
            key: 'payments.platform_fee_bp',
            label: settingLabel('payments.platform_fee_bp'),
            description: both(
                'settings_catalogue.payments.platform_fee_bp.description',
            ),
            type: 'bp',
            min: 0,
            max: 10000,
            allowed: null,
            scopes: ['global', 'speciality', 'doctor'],
            effect: 'new_records',
            sensitive: true,
            needsStepUp: true,
            stepUpClass: 'money',
            default: 2000,
        },
        canEdit: true,
        canSeeHistory: true,
        global: {
            scope: 'global',
            scopeId: null,
            scopeLabel: null,
            value: 2000,
            isCleared: false,
            expectedVersion: 4,
            clearUrl: null,
        },
        overrides: [
            {
                scope: 'speciality',
                scopeId: 'sp-1',
                scopeLabel: 'Paediatrics',
                value: 1500,
                isCleared: false,
                expectedVersion: 2,
                clearUrl: `${FEE}/overrides/speciality/sp-1`,
            },
        ],
        scheduled: [
            {
                changeId: 'c1',
                scope: 'global',
                scopeId: null,
                scopeLabel: null,
                action: 'set',
                value: 2500,
                effectiveFrom: '2027-01-01T00:00:00+06:00',
                changedBy: 'Rafiq Hasan',
                cancelUrl: `${FEE}/scheduled/c1/cancel`,
            },
        ],
        prefill: undefined,
        write: { stepUp: true },
        actions: {
            preview: `${FEE}/preview`,
            save: FEE,
            history: `${FEE}/history`,
            scopeTargets: {
                speciality: '/admin/settings/scope-targets/speciality',
                doctor: '/admin/settings/scope-targets/doctor',
            },
            back: '/admin/settings',
        },
        ...over,
    };
}

const PIN = '/admin/settings/pin.max_attempts';

/** AD-32 editor of a sign-in limit (one of the 13 keys behind a role step-up, decision 52). */
export function pinLimitShow(): SettingShowPageProps {
    return settingShow({
        definition: {
            key: 'pin.max_attempts',
            label: settingLabel('pin.max_attempts'),
            description: both(
                'settings_catalogue.pin.max_attempts.description',
            ),
            type: 'int',
            min: 3,
            max: 10,
            allowed: null,
            scopes: ['global'],
            effect: 'now',
            sensitive: true,
            needsStepUp: true,
            stepUpClass: 'role',
            default: 5,
        },
        global: {
            scope: 'global',
            scopeId: null,
            scopeLabel: null,
            value: 5,
            isCleared: false,
            expectedVersion: 1,
            clearUrl: null,
        },
        overrides: [],
        scheduled: [],
        actions: {
            preview: `${PIN}/preview`,
            save: PIN,
            history: `${PIN}/history`,
            scopeTargets: {},
            back: '/admin/settings',
        },
    });
}

export const FEE_URL = FEE;
export const PIN_URL = PIN;

/** What the preview of a fee of 18 % answers. */
export function feePreview(over: Partial<SettingPreview> = {}): SettingPreview {
    return {
        value: 1800,
        effect: 'new_records',
        effectiveFrom: '2026-12-20T10:00:00+06:00',
        problems: [],
        warnings: [],
        ...over,
    };
}

export function settingHistory(): SettingHistoryPageProps {
    return {
        definition: {
            key: 'payments.platform_fee_bp',
            label: settingLabel('payments.platform_fee_bp'),
            type: 'bp',
        },
        history: pageOf([
            {
                id: 'h3',
                action: 'cancel',
                scope: 'global',
                scopeLabel: null,
                oldValue: 2500,
                newValue: null,
                reason: 'The January rate is not agreed yet.',
                changedBy: 'Rafiq Hasan',
                changedAt: '2026-12-12T11:20:00+06:00',
                effectiveFrom: '2026-12-12T11:20:00+06:00',
                cancelled: null,
                useAgainUrl: null,
            },
            {
                id: 'h2',
                action: 'set',
                scope: 'global',
                scopeLabel: null,
                oldValue: 1800,
                newValue: 2500,
                reason: 'January rate.',
                changedBy: 'Rafiq Hasan',
                changedAt: '2026-12-10T09:00:00+06:00',
                effectiveFrom: '2027-01-01T00:00:00+06:00',
                cancelled: {
                    by: 'Rafiq Hasan',
                    at: '2026-12-12T11:20:00+06:00',
                },
                useAgainUrl: `${FEE}?use=h2`,
            },
            {
                id: 'h1',
                action: 'set',
                scope: 'global',
                scopeLabel: null,
                oldValue: 2000,
                newValue: 1800,
                reason: 'Launch offer for Barguna, agreed with the owner on 04/12/2026.',
                changedBy: 'Rafiq Hasan',
                changedAt: '2026-12-04T09:00:00+06:00',
                effectiveFrom: '2026-12-04T09:00:00+06:00',
                cancelled: null,
                useAgainUrl: `${FEE}?use=h1`,
            },
        ]),
        actions: { back: FEE },
    };
}

// ---------------------------------------------------------------- AD-38 brand

export const BRAND_TOKENS: Record<string, string> = {
    primary: '#0E7C74',
    on_primary: '#FFFFFF',
    ai: '#5B47D6',
    perk: '#8A5F00',
    danger: '#C62828',
    surface: '#FFFFFF',
    text: '#0F1B2A',
};

/** The seven pairs of BrandTokens::pairs() for the design colours (ratios as the server rounds them). */
export const BRAND_CONTRAST: ContrastPair[] = [
    { name: 'text on surface', ratio: 17.27, passes: true },
    { name: 'text on primary/50', ratio: 15.7, passes: true },
    { name: 'on_primary on primary', ratio: 5.07, passes: true },
    { name: 'white on ai', ratio: 6.26, passes: true },
    { name: 'white on danger', ratio: 5.62, passes: true },
    { name: 'white on perk', ratio: 5.55, passes: true },
    { name: 'primary/700 on surface', ratio: 7.29, passes: true },
];

/**
 * What POST /admin/brand/preview answers for primary #4FC3B8 (a light teal): the primary scale in
 * the same steps ColourScale derives (values worked out the same way, linear-light mixes) and the
 * contrast pairs, two of them failing. Only the primary changes, so only its variables are sent.
 */
export const LIGHT_PRIMARY = '#4FC3B8';

export function lightPrimaryPreview(): {
    cssVars: Record<string, string>;
    contrast: ContrastPair[];
} {
    const scale: Record<number, string> = {
        50: '#F7FBFA',
        100: '#EBF6F4',
        200: '#DBEEEB',
        300: '#C2E4DF',
        400: '#9DD6CF',
        500: '#78CBC2',
        600: LIGHT_PRIMARY,
        700: '#47B0A6',
        800: '#3FA096',
        900: '#368C84',
    };

    return {
        cssVars: Object.fromEntries(
            Object.entries(scale).map(([step, hex]) => [
                `--dorodi-primary-${step}`,
                hex,
            ]),
        ),
        contrast: BRAND_CONTRAST.map((pair) => {
            if (pair.name === 'on_primary on primary') {
                return { ...pair, ratio: 2.14, passes: false };
            }
            if (pair.name === 'primary/700 on surface') {
                return { ...pair, ratio: 2.62, passes: false };
            }
            if (pair.name === 'text on primary/50') {
                return { ...pair, ratio: 16.63 };
            }

            return pair;
        }),
    };
}

export function brandProps(over: Partial<BrandPageProps> = {}): BrandPageProps {
    return {
        values: {
            nameEn: 'Dorodi',
            nameBn: 'দরদী',
            logo: null,
            colourTokens: { ...BRAND_TOKENS },
            supportPhone: '01334000000',
        },
        brandVersion: 7,
        tokenNames: Object.keys(BRAND_TOKENS),
        contrast: BRAND_CONTRAST,
        write: { stepUp: true },
        actions: {
            preview: '/admin/brand/preview',
            uploadLogo: '/admin/brand/logo',
            save: '/admin/brand',
            history: '/admin/brand/history',
        },
        ...over,
    };
}

export function brandHistory(): BrandHistoryPageProps {
    return {
        history: pageOf([
            {
                id: 'b3',
                key: 'brand.support_phone',
                oldValue: '01334000000',
                newValue: '01334000001',
                oldLogoUrl: null,
                newLogoUrl: null,
                reason: 'New support line from January.',
                changedBy: 'Rafiq Hasan',
                changedAt: '2026-12-13T10:00:00+06:00',
                brandVersion: 8,
            },
            {
                id: 'b2',
                key: 'brand.colour_tokens',
                oldValue: { primary: '#0A6B64' },
                newValue: { primary: '#0E7C74' },
                oldLogoUrl: null,
                newLogoUrl: null,
                reason: 'Primary colour from the brand book.',
                changedBy: 'Rafiq Hasan',
                changedAt: '2026-12-02T15:30:00+06:00',
                brandVersion: 7,
            },
            {
                id: 'b1',
                key: 'brand.name_bn',
                oldValue: 'ডরোডি',
                newValue: 'দরদী',
                oldLogoUrl: null,
                newLogoUrl: null,
                reason: 'Bangla name agreed with the owner.',
                changedBy: 'Rafiq Hasan',
                changedAt: '2026-11-30T12:00:00+06:00',
                brandVersion: 6,
            },
        ]),
        actions: { back: '/admin/brand', useAgain: '/admin/brand?use=7' },
    };
}

// ---------------------------------------------------------------- AD-34 coverage areas

function area(
    over: Partial<AreaNodeProp> & Pick<AreaNodeProp, 'id'>,
): AreaNodeProp {
    return {
        code: '1004',
        level: 'upazila',
        nameBn: '',
        nameEn: '',
        sort: 1,
        inCoverage: false,
        childCount: 0,
        coveredChildCount: 0,
        version: `W/"${over.id}"`,
        childrenUrl: null,
        updateUrl: `/admin/areas/${over.id}`,
        deleteUrl: `/admin/areas/${over.id}`,
        historyUrl: `/admin/areas/${over.id}/history`,
        ...over,
    };
}

/** The six upazilas of Barguna district, two covered (Figma AD-34 rows). */
export function areasProps(over: Partial<AreasPageProps> = {}): AreasPageProps {
    return {
        nodes: [
            area({
                id: 'u1',
                code: '100409',
                nameBn: 'বরগুনা সদর',
                nameEn: 'Barguna Sadar',
                sort: 1,
                inCoverage: true,
            }),
            area({
                id: 'u2',
                code: '100403',
                nameBn: 'আমতলী',
                nameEn: 'Amtali',
                sort: 2,
                inCoverage: true,
            }),
            area({
                id: 'u3',
                code: '100419',
                nameBn: 'বেতাগী',
                nameEn: 'Betagi',
                sort: 3,
            }),
            area({
                id: 'u4',
                code: '100428',
                nameBn: 'বামনা',
                nameEn: 'Bamna',
                sort: 4,
            }),
            area({
                id: 'u5',
                code: '100447',
                nameBn: 'পাথরঘাটা',
                nameEn: 'Patharghata',
                sort: 5,
            }),
            area({
                id: 'u6',
                code: '100485',
                nameBn: 'তালতলী',
                nameEn: 'Taltali',
                sort: 6,
            }),
        ],
        parent: {
            id: 'd1',
            nameBn: 'বরগুনা',
            nameEn: 'Barguna',
            level: 'district',
        },
        actions: {
            coverage: '/admin/areas/coverage',
            import: '/admin/areas/import',
        },
        ...over,
    };
}

/** The districts of Barisal division: Barguna partly covered (2 of 6). */
export function districtsProps(): AreasPageProps {
    return areasProps({
        nodes: [
            area({
                id: 'd1',
                code: '1004',
                level: 'district',
                nameBn: 'বরগুনা',
                nameEn: 'Barguna',
                sort: 1,
                inCoverage: true,
                childCount: 6,
                coveredChildCount: 2,
                childrenUrl: '/admin/areas/d1/children',
            }),
            area({
                id: 'd2',
                code: '1006',
                level: 'district',
                nameBn: 'বরিশাল',
                nameEn: 'Barishal',
                sort: 2,
                childCount: 10,
                childrenUrl: '/admin/areas/d2/children',
            }),
            area({
                id: 'd3',
                code: '1009',
                level: 'district',
                nameBn: 'ভোলা',
                nameEn: 'Bhola',
                sort: 3,
                childCount: 7,
                childrenUrl: '/admin/areas/d3/children',
            }),
            area({
                id: 'd4',
                code: '1078',
                level: 'district',
                nameBn: 'পটুয়াখালী',
                nameEn: 'Patuakhali',
                sort: 4,
                childCount: 8,
                childrenUrl: '/admin/areas/d4/children',
            }),
        ],
        parent: {
            id: 'v1',
            nameBn: 'বরিশাল',
            nameEn: 'Barishal',
            level: 'division',
        },
    });
}

// ---------------------------------------------------------------- AD-25, 26, 27, 35 rule data

const KIND_URL: Record<RuleSetKindProp, string> = {
    medicine_rules: '/admin/rule-data/medicine-rules',
    danger_signs: '/admin/rule-data/danger-signs',
    critical_values: '/admin/rule-data/critical-values',
    helplines: '/admin/rule-data/helplines',
    hospitals: '/admin/rule-data/hospitals',
    helper_topics: '/admin/rule-data/helper-topics',
    medicine_explanations: '/admin/rule-data/medicine-explanations',
};

export const ruleKindUrl = (kind: RuleSetKindProp) => KIND_URL[kind];

const COLUMNS: Record<
    RuleSetKindProp,
    [string, RuleEntryColumn['type'], string[] | null][]
> = {
    medicine_rules: [
        ['generic_name', 'text', null],
        ['medicine_id', 'text', null],
        ['list_tag', 'enum', ['O', 'A', 'B1', 'B2', 'blocked']],
        ['applies_when', 'text', null],
        ['on_violation', 'enum', ['allow', 'warn', 'refuse']],
        ['reason_en', 'text', null],
        ['reason_bn', 'text', null],
        ['note', 'text', null],
    ],
    danger_signs: [
        ['code', 'text', null],
        ['label_bn', 'text', null],
        ['label_en', 'text', null],
        [
            'applies_to',
            'enum',
            ['all', 'child', 'adult', 'pregnancy', 'elderly'],
        ],
        ['action', 'enum', ['emergency_first', 'duty_doctor_now']],
        ['ai_trigger_phrases_bn', 'text', null],
        ['ai_trigger_phrases_en', 'text', null],
    ],
    critical_values: [
        ['code', 'text', null],
        ['unit', 'text', null],
        ['low_critical', 'number', null],
        ['high_critical', 'number', null],
        ['message_bn', 'text', null],
        ['message_en', 'text', null],
    ],
    helplines: [
        ['name_en', 'text', null],
        ['name_bn', 'text', null],
        ['number', 'text', null],
        ['scope', 'enum', ['national', 'district', 'upazila']],
        ['area_code', 'area', null],
        ['available', 'text', null],
    ],
    hospitals: [
        ['upazila_code', 'area', null],
        ['name_en', 'text', null],
        ['name_bn', 'text', null],
        [
            'kind',
            'enum',
            [
                'upazila_health_complex',
                'district_hospital',
                'medical_college',
                'private',
                'clinic',
            ],
        ],
        ['phone', 'text', null],
        ['address', 'text', null],
        ['has_emergency', 'bool', null],
        ['lat', 'number', null],
        ['lng', 'number', null],
    ],
    helper_topics: [
        ['code', 'text', null],
        ['title_bn', 'text', null],
        ['title_en', 'text', null],
        ['body_bn', 'text', null],
        ['body_en', 'text', null],
        ['phrases_bn', 'text', null],
        ['phrases_en', 'text', null],
        ['speciality', 'text', null],
        ['source', 'text', null],
    ],
    medicine_explanations: [
        ['content', 'text', null],
        ['used_for_bn', 'text', null],
        ['used_for_en', 'text', null],
        ['cautions_bn', 'text', null],
        ['cautions_en', 'text', null],
        ['source', 'text', null],
    ],
};

/** The kind's columns as RuleDataPages::columns() sends them (words from admin_rules.column.*). */
export function ruleColumns(kind: RuleSetKindProp): RuleEntryColumn[] {
    return COLUMNS[kind].map(([key, type, allowed]) => ({
        key,
        label: both(`admin_rules.column.${kind}.${key}`),
        type,
        allowed,
    }));
}

type EntryValues = Record<string, string | number | boolean | null>;

const ENTRIES: Record<RuleSetKindProp, EntryValues[]> = {
    medicine_rules: [
        {
            generic_name: 'Paracetamol',
            medicine_id: 'MED-0001',
            list_tag: 'O',
            applies_when: 'age < 12 and dose > 15 mg/kg',
            on_violation: 'warn',
            reason_en: 'Dose above 15 mg/kg for a child.',
            reason_bn: 'শিশুর জন্য 15 mg/kg এর বেশি মাত্রা।',
            note: null,
        },
        {
            generic_name: 'Warfarin',
            medicine_id: 'MED-0142',
            list_tag: 'B1',
            applies_when: 'with aspirin',
            on_violation: 'refuse',
            reason_en: 'Bleeding risk with aspirin.',
            reason_bn: 'অ্যাসপিরিনের সাথে রক্তপাতের ঝুঁকি।',
            note: 'Sample row',
        },
        {
            generic_name: 'Amoxicillin',
            medicine_id: 'MED-0087',
            list_tag: 'A',
            applies_when: 'penicillin allergy',
            on_violation: 'refuse',
            reason_en: 'Penicillin allergy on record.',
            reason_bn: 'পেনিসিলিনে অ্যালার্জি আছে।',
            note: null,
        },
    ],
    danger_signs: [
        {
            code: 'chest_pain_sweat',
            label_bn: 'বুকে ব্যথা, সাথে ঘাম',
            label_en: 'Chest pain with sweating',
            applies_to: 'adult',
            action: 'emergency_first',
            ai_trigger_phrases_bn: 'বুক ব্যথা; ঘাম',
            ai_trigger_phrases_en: 'chest pain; sweating',
        },
        {
            code: 'no_breath',
            label_bn: 'শ্বাস নিতে কষ্ট হচ্ছে',
            label_en: 'Cannot breathe properly',
            applies_to: 'all',
            action: 'emergency_first',
            ai_trigger_phrases_bn: 'শ্বাসকষ্ট',
            ai_trigger_phrases_en: 'cannot breathe',
        },
        {
            code: 'baby_not_feeding',
            label_bn: 'শিশু খাচ্ছে না, খুব ঘুমঘুম',
            label_en: 'Baby not feeding, very sleepy',
            applies_to: 'child',
            action: 'duty_doctor_now',
            ai_trigger_phrases_bn: 'খাচ্ছে না',
            ai_trigger_phrases_en: 'not feeding',
        },
        {
            code: 'pregnancy_bleeding',
            label_bn: 'গর্ভাবস্থায় অনেক রক্তপাত',
            label_en: 'Heavy bleeding in pregnancy',
            applies_to: 'pregnancy',
            action: 'emergency_first',
            ai_trigger_phrases_bn: 'রক্তপাত',
            ai_trigger_phrases_en: 'bleeding',
        },
    ],
    critical_values: [
        {
            code: 'potassium',
            unit: 'mmol/L',
            low_critical: 2.8,
            high_critical: 6.2,
            message_bn: 'পটাশিয়াম বিপজ্জনক মাত্রায়',
            message_en: 'Potassium at a dangerous level',
        },
        {
            code: 'glucose_random',
            unit: 'mmol/L',
            low_critical: 2.8,
            high_critical: 25,
            message_bn: 'রক্তে শর্করা বিপজ্জনক মাত্রায়',
            message_en: 'Blood glucose at a dangerous level',
        },
        {
            code: 'haemoglobin',
            unit: 'g/dL',
            low_critical: 7,
            high_critical: 20,
            message_bn: 'হিমোগ্লোবিন বিপজ্জনক মাত্রায়',
            message_en: 'Haemoglobin at a dangerous level',
        },
        {
            code: 'platelets',
            unit: 'x10^9/L',
            low_critical: 50,
            high_critical: 1000,
            message_bn: 'প্লাটিলেট বিপজ্জনক মাত্রায়',
            message_en: 'Platelets at a dangerous level',
        },
    ],
    helplines: [
        {
            name_en: 'Police, fire, ambulance',
            name_bn: 'পুলিশ, ফায়ার, অ্যাম্বুলেন্স',
            number: '999',
            scope: 'national',
            area_code: null,
            available: '24/7',
        },
        {
            name_en: 'Shastho Batayon health line',
            name_bn: 'স্বাস্থ্য বাতায়ন',
            number: '16263',
            scope: 'national',
            area_code: null,
            available: '24/7',
        },
        {
            name_en: 'Women and children helpline',
            name_bn: 'নারী ও শিশু হেল্পলাইন',
            number: '109',
            scope: 'national',
            area_code: null,
            available: '24/7',
        },
    ],
    hospitals: [
        {
            upazila_code: '100409',
            name_en: 'Barguna General Hospital',
            name_bn: 'বরগুনা জেনারেল হাসপাতাল',
            kind: 'district_hospital',
            phone: '0448862000',
            address: 'Hospital Road, Barguna',
            has_emergency: true,
            lat: 22.159,
            lng: 90.126,
        },
        {
            upazila_code: '100403',
            name_en: 'Amtali Upazila Health Complex',
            name_bn: 'আমতলী উপজেলা স্বাস্থ্য কমপ্লেক্স',
            kind: 'upazila_health_complex',
            phone: '0442256000',
            address: 'Amtali, Barguna',
            has_emergency: true,
            lat: 22.137,
            lng: 90.229,
        },
    ],
    helper_topics: [
        {
            code: 'fever',
            title_bn: 'নমুনা: জ্বর',
            title_en: 'Sample: fever',
            body_bn: 'এটি একটি নমুনা লেখা।',
            body_en: 'This is a sample text.',
            phrases_bn: 'জ্বর | গা গরম',
            phrases_en: 'fever | jor',
            speciality: 'general-practice',
            source: 'Sample data',
        },
    ],
    medicine_explanations: [
        {
            content: 'paracetamol',
            used_for_bn: 'নমুনা: এই ওষুধ কিসের জন্য।',
            used_for_en: 'Sample: what this medicine is for.',
            cautions_bn: 'নমুনা: কী খেয়াল রাখতে হবে।',
            cautions_en: 'Sample: what to be careful about.',
            source: 'Sample data',
        },
    ],
};

function version(
    kind: RuleSetKindProp,
    id: string,
    over: Partial<RuleSetVersionRow>,
): RuleSetVersionRow {
    return {
        id,
        versionNo: 1,
        status: 'draft',
        title: '',
        author: 'Shahana Begum',
        publisher: null,
        publishedAt: null,
        sampleMode: true,
        showUrl: `${KIND_URL[kind]}/${id}`,
        ...over,
    };
}

/** v3 draft, v2 live, v1 retired: Figma AD-25's three rows. */
export function ruleVersions(kind: RuleSetKindProp): RuleSetVersionRow[] {
    return [
        version(kind, 'set-3', {
            versionNo: 3,
            status: 'draft',
            title: 'Sample rules, winter update',
        }),
        version(kind, 'set-2', {
            versionNo: 2,
            status: 'active',
            title: 'Sample rules',
            publisher: 'Shahana Begum',
            publishedAt: '2026-11-28T16:40:00+06:00',
        }),
        version(kind, 'set-1', {
            versionNo: 1,
            status: 'retired',
            title: 'First sample list',
            publisher: 'Shahana Begum',
            publishedAt: '2026-11-20T11:05:00+06:00',
        }),
    ];
}

export function ruleIndex(
    kind: RuleSetKindProp,
    over: Partial<RuleDataIndexPageProps> = {},
): RuleDataIndexPageProps {
    return {
        kind,
        versions: pageOf(ruleVersions(kind)),
        canManage: true,
        actions: { createDraft: KIND_URL[kind] },
        ...over,
    };
}

function entryRows(
    kind: RuleSetKindProp,
    setId: string,
    editable: boolean,
): RuleEntryRow[] {
    return ENTRIES[kind].map((values, at) => {
        const url = `${KIND_URL[kind]}/${setId}/entries/e-${at + 1}`;

        return {
            id: `e-${at + 1}`,
            values,
            updateUrl: editable ? url : null,
            deleteUrl: editable ? url : null,
        };
    });
}

/** The editor of one version: a draft the manager may change, or a version in review. */
export function ruleShow(
    kind: RuleSetKindProp,
    status: 'draft' | 'in_review' = 'draft',
    over: Partial<RuleSetPageProps> = {},
): RuleSetPageProps {
    const draft = status === 'draft';
    const set = draft ? 'set-3' : 'set-4';
    const at = `${KIND_URL[kind]}/${set}`;

    return {
        kind,
        set: {
            ...version(kind, set, {
                versionNo: draft ? 3 : 4,
                status,
                title: draft
                    ? 'Sample rules, winter update'
                    : 'Sample rules, January',
            }),
            changeNote: 'Adds the winter rows agreed with the medical lead.',
            sendBackReason: null,
        },
        columns: ruleColumns(kind),
        entries: pageOf(entryRows(kind, set, draft)),
        filters: { q: null },
        canManage: true,
        write: { stepUp: true },
        actions: {
            addEntry: draft ? `${at}/entries` : null,
            reorder: draft ? `${at}/entries/reorder` : null,
            import: draft ? `${at}/import` : null,
            submit: draft ? `${at}/submit` : null,
            sendBack: draft ? null : `${at}/send-back`,
            publish: draft ? null : `${at}/publish`,
            diff: `${at}/diff`,
            history: `${at}/history`,
            back: KIND_URL[kind],
        },
        ...over,
    };
}

export function ruleDiff(
    kind: RuleSetKindProp = 'medicine_rules',
): RuleSetDiffPageProps {
    const [first, second, third] = ENTRIES[kind];

    return {
        kind,
        set: version(kind, 'set-3', {
            versionNo: 3,
            status: 'draft',
            title: 'Sample rules, winter update',
        }),
        against: version(kind, 'set-2', {
            versionNo: 2,
            status: 'active',
            title: 'Sample rules',
            publisher: 'Shahana Begum',
            publishedAt: '2026-11-28T16:40:00+06:00',
        }),
        added: third ? [third] : [],
        removed: second
            ? [
                  {
                      ...second,
                      generic_name: 'Metamizole',
                      medicine_id: 'MED-0201',
                  },
              ]
            : [],
        changed: first
            ? [
                  {
                      naturalKey: 'MED-0001',
                      fields: [
                          { field: 'on_violation', old: 'allow', new: 'warn' },
                          {
                              field: 'reason_en',
                              old: null,
                              new: 'Dose above 15 mg/kg for a child.',
                          },
                      ],
                  },
              ]
            : [],
        actions: { back: `${KIND_URL[kind]}/set-3` },
    };
}

// ---------------------------------------------------------------- AD-07 roles

const ROLE_NAMES: [string, string, string, string, number][] = [
    ['ADM', 'staff', 'Admin', 'অ্যাডমিন', 2],
    ['APR', 'staff', 'Approver', 'অনুমোদনকারী', 1],
    ['OPS', 'staff', 'Operations', 'অপারেশনস', 3],
    ['FIN', 'staff', 'Finance', 'ফাইন্যান্স', 2],
    ['CE', 'staff', 'Content editor', 'কনটেন্ট এডিটর', 1],
    ['ML', 'staff', 'Medical lead', 'মেডিকেল লিড', 1],
    ['HW', 'staff', 'Health worker', 'স্বাস্থ্যকর্মী', 4],
    ['PU', 'partner', 'Partner user', 'পার্টনার ব্যবহারকারী', 6],
    ['DOC', 'doctor', 'Doctor', 'ডাক্তার', 12],
    ['DUT', 'doctor', 'Duty doctor', 'ডিউটি ডাক্তার', 3],
    ['SUP', 'doctor', 'Duty supervisor', 'ডিউটি সুপারভাইজার', 1],
    ['PAT', 'patient', 'Patient', 'রোগী', 40],
    ['FAD', 'patient', 'Family adult', 'পরিবারের প্রাপ্তবয়স্ক সদস্য', 9],
    ['CG', 'patient', 'Caregiver', 'পরিচর্যাকারী', 2],
];

export function roleRow(code: string): RoleRow {
    const found = ROLE_NAMES.find(([at]) => at === code);

    if (!found) {
        throw new Error(`No sample role ${code}`);
    }

    const [, accountKind, nameEn, nameBn, holderCount] = found;

    return {
        id: `r-${code.toLowerCase()}`,
        code,
        nameBn,
        nameEn,
        accountKind,
        isSystem: true,
        holderCount,
        showUrl: `/admin/roles/r-${code.toLowerCase()}`,
    };
}

export function rolesIndex(): RolesIndexPageProps {
    return {
        roles: pageOf([
            ...ROLE_NAMES.map(([code]) => roleRow(code)),
            {
                id: 'r-ops-night',
                code: 'OPSN',
                nameBn: 'রাতের অপারেশনস',
                nameEn: 'Night operations',
                accountKind: 'staff',
                isSystem: false,
                holderCount: 0,
                showUrl: '/admin/roles/r-ops-night',
            },
        ]),
        actions: { duplicate: '/admin/roles' },
    };
}

function permission(
    key: string,
    module: string,
    letter: RolePermissionRow['letter'],
    over: Partial<RolePermissionRow> = {},
): RolePermissionRow {
    return {
        key,
        label: permissionLabel(key),
        module,
        granted: letter !== 'N' && letter !== null,
        touchesHealthData: false,
        protected: false,
        outsideCeiling: false,
        letter,
        ...over,
    };
}

/** The permission rows of AD-07's right card, for the OPS role (letters from the matrix). */
function opsPermissions(): RolePermissionRow[] {
    return [
        permission('foundation.menus.read_own', 'M01', 'A', {
            protected: true,
        }),
        permission('foundation.users.lock', 'M01', 'R'),
        permission('accounts.assist.lookup_phone', 'M02', 'R'),
        permission('accounts.phone_move.approve', 'M02', 'A'),
        permission('doctors.applications.decide', 'M03', 'N'),
        permission('doctors.roster.manage', 'M03', 'A'),
        permission('doctors.bank_details.read', 'M03', 'N'),
        permission('prescriptions.prescriptions.read', 'M06', 'N', {
            touchesHealthData: true,
            outsideCeiling: true,
        }),
        permission('vault.records.read', 'M07', 'N', {
            touchesHealthData: true,
            outsideCeiling: true,
        }),
        permission('admin.dashboard.read', 'M11', 'S'),
        permission('admin.areas.manage', 'M11', 'A'),
        permission('settings.edit', 'M11', 'N'),
        permission('admin.reports.run', 'M11', 'S', {
            touchesHealthData: true,
        }),
    ];
}

export function roleShow(
    code: 'OPS' | 'ADM' | 'CE' = 'OPS',
    over: Partial<RoleShowPageProps> = {},
): RoleShowPageProps {
    const row = roleRow(code);
    const at = row.showUrl;
    const fixed = code === 'ADM';
    const permissions =
        code === 'CE'
            ? [
                  permission('foundation.menus.read_own', 'M01', 'A', {
                      protected: true,
                  }),
                  permission('admin.web_pages.edit', 'M11', 'A'),
                  permission('settings.edit_content', 'M11', 'A'),
                  permission('admin.clinical_rules.read', 'M11', 'A'),
                  permission('vault.records.read', 'M07', 'N', {
                      touchesHealthData: true,
                      outsideCeiling: true,
                  }),
                  permission('prescriptions.prescriptions.read', 'M06', 'N', {
                      touchesHealthData: true,
                      outsideCeiling: true,
                  }),
                  permission('admin.reports.run', 'M11', 'N', {
                      touchesHealthData: true,
                      outsideCeiling: true,
                  }),
              ]
            : fixed
              ? opsPermissions().map((one) => ({
                    ...one,
                    granted: true,
                    letter: 'A' as const,
                    protected: true,
                    outsideCeiling: false,
                }))
              : opsPermissions();

    return {
        role: {
            ...row,
            basedOn: null,
            noHealthData: code === 'CE',
            isFixed: fixed,
        },
        version: `W/"${code}-1"`,
        permissions,
        write: { stepUp: true },
        actions: {
            savePermissions: fixed ? null : `${at}/permissions`,
            delete: null,
            history: `${at}/history`,
            back: '/admin/roles',
        },
        ...over,
    };
}

// ---------------------------------------------------------------- AD-08 staff

export const STAFF_ROLE_OPTIONS: StaffRoleOption[] = [
    { code: 'ADM', nameBn: 'অ্যাডমিন', nameEn: 'Admin', needsEnrolment: true },
    {
        code: 'APR',
        nameBn: 'অনুমোদনকারী',
        nameEn: 'Approver',
        needsEnrolment: false,
    },
    {
        code: 'OPS',
        nameBn: 'অপারেশনস',
        nameEn: 'Operations',
        needsEnrolment: false,
    },
    { code: 'FIN', nameBn: 'ফাইন্যান্স', nameEn: 'Finance', needsEnrolment: false },
    {
        code: 'CE',
        nameBn: 'কনটেন্ট এডিটর',
        nameEn: 'Content editor',
        needsEnrolment: false,
    },
    {
        code: 'ML',
        nameBn: 'মেডিকেল লিড',
        nameEn: 'Medical lead',
        needsEnrolment: false,
    },
    {
        code: 'HW',
        nameBn: 'স্বাস্থ্যকর্মী',
        nameEn: 'Health worker',
        needsEnrolment: false,
    },
];

function staff(
    userId: string,
    displayName: string,
    roles: string[],
    over: Partial<StaffRow> = {},
): StaffRow {
    return {
        userId,
        displayName,
        title: null,
        phoneMasked: `*******${userId.slice(-3).padStart(3, '0')}`,
        roles,
        status: 'active',
        enrolled: true,
        isSample: false,
        showUrl: `/admin/staff/${userId}`,
        lastSignInAt: '2026-12-05T09:02:00+06:00',
        ...over,
    };
}

/** Figma AD-08's six rows. */
export const STAFF_ROWS: StaffRow[] = [
    staff('u001', 'Nadia Rahman', ['OPS'], { title: 'Operations lead' }),
    staff('u002', 'Kamrul Islam', ['FIN'], {
        lastSignInAt: '2026-12-04T17:45:00+06:00',
    }),
    staff('u003', 'Tania Akter', ['CE'], {
        enrolled: false,
        lastSignInAt: null,
    }),
    staff('u004', 'Shahana Begum', ['APR', 'ML'], { title: 'Medical lead' }),
    staff('u005', 'Morium Khatun', ['HW'], {
        title: 'Health worker, Barguna',
        isSample: true,
    }),
    staff('u006', 'Jahid Hasan', ['OPS'], {
        status: 'locked',
        lastSignInAt: '2026-11-28T12:30:00+06:00',
    }),
];

export function staffIndex(
    login: Login = 'ADM',
    over: Partial<StaffIndexPageProps> = {},
): StaffIndexPageProps {
    const admin = login === 'ADM';
    const rows = admin
        ? STAFF_ROWS
        : STAFF_ROWS.map((row) => ({ ...row, showUrl: null }));

    return {
        staff: pageOf(rows, { total: 19 }),
        filters: { role: null, status: null, q: null },
        roleOptions: STAFF_ROLE_OPTIONS,
        actions: {
            invite: admin ? '/admin/staff/invite' : null,
            lock: Object.fromEntries(
                rows
                    .filter((row) => row.status === 'active')
                    .map((row) => [
                        row.userId,
                        `/admin/staff/${row.userId}/lock`,
                    ]),
            ),
            unlock: Object.fromEntries(
                rows
                    .filter((row) => row.status === 'locked')
                    .map((row) => [
                        row.userId,
                        `/admin/staff/${row.userId}/unlock`,
                    ]),
            ),
        },
        ...over,
    };
}

const APPROVAL: StaffApprovalRow = {
    approvalId: 'a1',
    action: 'staff_phone_change',
    targetUserId: 'u007',
    targetName: 'Karim Uddin',
    targetUrl: '/admin/staff/u007',
    requestedByName: 'Nadia Rahman',
    reason: 'Lost his SIM on the trip to Amtali.',
    newPhoneMasked: '*******222',
    isMine: false,
    createdAt: '2026-12-20T12:00:00+06:00',
    expiresAt: '2026-12-20T13:00:00+06:00',
    approveUrl: '/admin/staff-approvals/a1/approve',
    refuseUrl: '/admin/staff-approvals/a1/refuse',
    cancelUrl: null,
};

export function approvalsProps(
    rows?: StaffApprovalRow[],
): StaffApprovalsPageProps {
    return {
        approvals: pageOf(
            rows ?? [
                APPROVAL,
                {
                    ...APPROVAL,
                    approvalId: 'a2',
                    action: 'second_step_reset',
                    targetUserId: 'u008',
                    targetName: 'Selina Parvin',
                    targetUrl: '/admin/staff/u008',
                    requestedByName: 'Rafiq Hasan',
                    reason: 'New phone, the authenticator app is gone.',
                    newPhoneMasked: null,
                    isMine: true,
                    approveUrl: null,
                    refuseUrl: null,
                    cancelUrl: '/admin/staff-approvals/a2/cancel',
                },
            ],
        ),
    };
}

export function staffShow(
    over: Partial<StaffShowPageProps> = {},
): StaffShowPageProps {
    return {
        profile: {
            userId: 'u001',
            displayName: 'Nadia Rahman',
            title: 'Operations lead',
            bmdcNumber: null,
            phoneMasked: '*******001',
            status: 'active',
            isSample: false,
            version: 'W/"p1"',
        },
        roles: { codes: ['OPS'], rolesVersion: 'W/"s1"' },
        roleOptions: STAFF_ROLE_OPTIONS,
        secondStep: { method: 'totp', enrolled: true, enrolUntil: null },
        isSelf: false,
        needsApprover: false,
        approvals: [],
        write: { stepUp: true },
        actions: {
            updateProfile: '/admin/staff/u001',
            setBmdc: '/admin/staff/u001/bmdc',
            changePhone: '/admin/staff/u001/phone',
            setRoles: '/admin/staff/u001/roles',
            lock: '/admin/staff/u001/lock',
            unlock: null,
            resetSecondStep: '/admin/staff/u001/reset-second-step',
            reopenInvite: null,
            history: '/admin/staff/u001/history',
            back: '/admin/staff',
            approvals: '/admin/staff-approvals',
        },
        ...over,
    };
}

// ---------------------------------------------------------------- AD-39 / AD-40 CMS

function cell(
    entryId: string,
    title: string,
    over: Partial<NonNullable<CmsSlugRow['bn']>> = {},
): NonNullable<CmsSlugRow['bn']> {
    return {
        entryId,
        status: 'published',
        title,
        isLegalDraft: false,
        scheduledFor: null,
        editUrl: `/admin/cms/entries/${entryId}`,
        ...over,
    };
}

const PAGE_ROWS: CmsSlugRow[] = [
    {
        slug: 'about',
        kind: 'page',
        sort: 0,
        bn: cell('e1', 'আমাদের কথা'),
        en: cell('e2', 'About us'),
    },
    {
        slug: 'prices',
        kind: 'page',
        sort: 0,
        bn: cell('e3', 'দাম', { status: 'draft' }),
        en: cell('e4', 'Prices', { status: 'draft' }),
    },
    {
        slug: 'privacy',
        kind: 'legal',
        sort: 2,
        bn: cell('e5', 'গোপনীয়তা নীতি', { isLegalDraft: true }),
        en: cell('e6', 'Privacy notice', { isLegalDraft: true }),
    },
    {
        slug: 'terms',
        kind: 'legal',
        sort: 1,
        bn: cell('e7', 'শর্তাবলি', { isLegalDraft: true }),
        en: cell('e8', 'Terms of use', { isLegalDraft: true }),
    },
    {
        slug: 'booking',
        kind: 'faq',
        sort: 1,
        bn: cell('e9', 'বুকিং নিয়ে প্রশ্ন'),
        en: cell('e10', 'Booking questions'),
    },
    {
        slug: 'payments',
        kind: 'faq',
        sort: 2,
        bn: null,
        en: cell('e11', 'Payment questions', { status: 'draft' }),
    },
    {
        slug: 'help',
        kind: 'page',
        sort: 0,
        bn: null,
        en: cell('e12', 'Help', {
            status: 'draft',
            scheduledFor: '2026-12-24T09:00:00+06:00',
        }),
    },
];

const POST_ROWS: CmsSlugRow[] = [
    {
        slug: 'winter-cough-children',
        kind: 'post',
        sort: 0,
        bn: cell('p1', 'শিশুদের শীতের কাশি'),
        en: null,
    },
    {
        slug: 'dengue-signs',
        kind: 'post',
        sort: 0,
        bn: cell('p2', 'ডেঙ্গু: কখন হাসপাতালে যাবেন', {
            status: 'draft',
            scheduledFor: '2026-12-22T08:00:00+06:00',
        }),
        en: cell('p3', 'Dengue: signs to go to hospital', {
            status: 'draft',
            scheduledFor: '2026-12-22T08:00:00+06:00',
        }),
    },
    {
        slug: 'video-consult',
        kind: 'post',
        sort: 0,
        bn: cell('p4', 'ভিডিও পরামর্শ কীভাবে হয়', { status: 'draft' }),
        en: null,
    },
];

export function cmsIndex(
    type: 'pages' | 'posts',
    over: Partial<CmsIndexPageProps> = {},
): CmsIndexPageProps {
    return {
        type,
        entries: pageOf(type === 'pages' ? PAGE_ROWS : POST_ROWS),
        kinds:
            type === 'pages' ? ['page', 'faq', 'legal', 'service'] : ['post'],
        filters: { kind: null, status: null, q: null },
        actions: { create: `/admin/cms/${type}` },
        ...over,
    };
}

/** The editor of a post in English: a heading, a paragraph with a link, a picture, a callout. */
export function cmsEdit(
    over: Partial<CmsEditPageProps> = {},
): CmsEditPageProps {
    const at = '/admin/cms/entries/p3';

    return {
        entry: {
            id: 'p3',
            kind: 'post',
            slug: 'dengue-signs',
            locale: 'en',
            status: 'draft',
            isLegalDraft: false,
            sort: 0,
            version: 'W/"p3-1"',
            publishedVersionNo: null,
            scheduledVersionNo: 2,
            scheduledFor: '2026-12-22T08:00:00+06:00',
        },
        sibling: {
            locale: 'bn',
            entryId: 'p2',
            editUrl: '/admin/cms/entries/p2',
        },
        draft: {
            versionNo: 2,
            title: 'Dengue: signs to go to hospital',
            summary: 'Five signs that mean a hospital visit today.',
            blocks: [
                {
                    type: 'heading',
                    level: 2,
                    text: 'Go to hospital today if you see',
                },
                {
                    type: 'paragraph',
                    spans: [
                        {
                            text: 'Belly pain, vomiting three times or more, or bleeding gums. ',
                        },
                        {
                            text: 'Read the DGHS advice',
                            href: 'https://dghs.gov.bd',
                        },
                        { text: '.' },
                    ],
                },
                {
                    type: 'image',
                    fileId: 'f1',
                    url: '/brand/dorodi-mark-full-colour.svg',
                    alt: 'A mosquito net over a bed',
                    caption: 'Sleep under a net, day and night.',
                },
                {
                    type: 'callout',
                    tone: 'warning',
                    spans: [
                        {
                            text: 'Call 999 if the person is very sleepy or cold.',
                        },
                    ],
                },
            ],
            seo: { title: 'Dengue signs', description: null },
        },
        versions: [
            {
                id: 'v2',
                versionNo: 2,
                editedBy: 'Tania Akter',
                createdAt: '2026-12-19T10:00:00+06:00',
                isPublished: false,
                isScheduled: true,
                restoreUrl: `${at}/restore/v2`,
            },
            {
                id: 'v1',
                versionNo: 1,
                editedBy: 'Tania Akter',
                createdAt: '2026-12-18T16:10:00+06:00',
                isPublished: false,
                isScheduled: false,
                restoreUrl: `${at}/restore/v1`,
            },
        ],
        canPublishAsFinal: false,
        canClearLegalDraft: false,
        imageDeleteUrls: { f1: '/admin/cms/images/f1' },
        topics: {
            chosen: ['t3', 't1'],
            options: [
                {
                    id: 't1',
                    nameBn: 'শিশুর স্বাস্থ্য',
                    nameEn: 'Child health',
                    isActive: true,
                },
                {
                    id: 't2',
                    nameBn: 'ডায়াবেটিস',
                    nameEn: 'Diabetes',
                    isActive: true,
                },
                {
                    id: 't3',
                    nameBn: 'জ্বর ও সংক্রমণ',
                    nameEn: 'Fever and infection',
                    isActive: true,
                },
                {
                    id: 't4',
                    nameBn: 'মৌসুমি রোগ',
                    nameEn: 'Seasonal illness',
                    isActive: false,
                },
            ],
            max: 3,
            saveUrl: `${at}/topics`,
            listUrl: '/admin/cms/topics',
        },
        actions: {
            saveVersion: `${at}/versions`,
            publish: `${at}/publish`,
            unpublish: `${at}/unpublish`,
            legalDraft: null,
            order: `${at}/order`,
            uploadImage: '/admin/cms/images',
            history: '/admin/cms/p3/history',
            back: '/admin/cms/posts',
        },
        ...over,
    };
}

/** The editor of the terms (legal, published, back to "Legal draft" after a new version). */
export function cmsLegalEdit(): CmsEditPageProps {
    const at = '/admin/cms/entries/e8';

    return cmsEdit({
        entry: {
            id: 'e8',
            kind: 'legal',
            slug: 'terms',
            locale: 'en',
            status: 'published',
            isLegalDraft: true,
            sort: 1,
            version: 'W/"e8-3"',
            publishedVersionNo: 3,
            scheduledVersionNo: null,
            scheduledFor: null,
        },
        sibling: {
            locale: 'bn',
            entryId: 'e7',
            editUrl: '/admin/cms/entries/e7',
        },
        draft: {
            versionNo: 3,
            title: 'Terms of use',
            summary: 'The rules of the service.',
            blocks: [
                { type: 'heading', level: 2, text: 'Who may use Dorodi' },
                {
                    type: 'paragraph',
                    spans: [
                        {
                            text: 'Anyone over 18, and children through a family adult.',
                        },
                    ],
                },
            ],
            seo: { title: 'Terms', description: null },
        },
        versions: [
            {
                id: 'v3',
                versionNo: 3,
                editedBy: 'Tania Akter',
                createdAt: '2026-12-18T10:00:00+06:00',
                isPublished: true,
                isScheduled: false,
                restoreUrl: `${at}/restore/v3`,
            },
            {
                id: 'v2',
                versionNo: 2,
                editedBy: 'Tania Akter',
                createdAt: '2026-12-10T10:00:00+06:00',
                isPublished: false,
                isScheduled: false,
                restoreUrl: `${at}/restore/v2`,
            },
        ],
        canPublishAsFinal: false,
        canClearLegalDraft: false,
        imageDeleteUrls: {},
        topics: null,
        actions: {
            saveVersion: `${at}/versions`,
            publish: `${at}/publish`,
            unpublish: `${at}/unpublish`,
            legalDraft: `${at}/legal-draft`,
            order: `${at}/order`,
            uploadImage: '/admin/cms/images',
            history: '/admin/cms/e8/history',
            back: '/admin/cms/pages',
        },
    });
}

// ---------------------------------------------------------------- record history (decision 48)

export const HISTORY_ENTRIES: AuditEntry[] = [
    {
        id: 'a3',
        occurred_at: '2026-12-19T10:30:00+06:00',
        action: 'role.permissions_changed',
        actor: { kind: 'user', label: 'Rafiq Hasan', role: 'ADM' },
        acting_for: null,
        reason: 'Operations now build the duty roster.',
        changes: [
            {
                field: 'added',
                kind: 'clear',
                before: null,
                after: 'doctors.roster.manage',
            },
        ],
    },
    {
        id: 'a2',
        occurred_at: '2026-12-12T15:05:00+06:00',
        action: 'role.permissions_changed',
        actor: { kind: 'user', label: 'Rafiq Hasan', role: 'ADM' },
        acting_for: null,
        reason: 'Number moves are checked by operations.',
        changes: [
            {
                field: 'added',
                kind: 'clear',
                before: null,
                after: 'accounts.phone_move.approve',
            },
            {
                field: 'removed',
                kind: 'clear',
                before: 'admin.settings.read_money',
                after: null,
            },
        ],
    },
    {
        id: 'a1',
        occurred_at: '2026-12-01T09:00:00+06:00',
        action: 'role.seeded',
        actor: { kind: 'system', label: null, role: null },
        acting_for: null,
        reason: null,
        changes: [],
    },
];

export function recordHistory(
    entries: AuditEntry[] = HISTORY_ENTRIES,
): RecordHistoryPageProps {
    return {
        subject: { type: 'role', label: 'Operations' },
        history: cursorOf(entries),
        actions: { back: '/admin/roles/r-ops' },
    };
}
