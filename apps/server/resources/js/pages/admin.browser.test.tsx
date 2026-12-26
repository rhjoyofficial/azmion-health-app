// plan-WP-09 step 5: every WP-09 admin page in a real browser (Chromium), beside its Figma frame
// (evidence/wp-09/figma/frames.md). The method of WP-07 (auth.browser.test.tsx): each page is
// rendered with props that satisfy types/admin-pages.d.ts (kit/test/admin-fixtures.ts) and the
// shared props of a signed-in admin, then shot full page as
// <FRAME>-<width>-<locale>[-night][-text130][-state].png. `KIT_RECORD_EVIDENCE=1` writes the shots
// into evidence/wp-09/, a normal run into node_modules/.cache/dorodi-evidence/wp-09/. Every shot
// asserts that the page fits its width (no sideways scroll; a wide table may scroll inside its own
// region).
// Main state of a page: bn and en, Light and Night at 1440, and 130 % text at 1440 (bn and en).
// Extra states (empty, error, refused, stale save, step-up dialog open, other logins): bn and en,
// Light, at 1440. At 360: AD-03 and the sidebar drawer open, bn and en (spec/06 admin is 1440x900,
// CR-15 the drawer at 360).
import { router } from '@inertiajs/react';
import type { ReactElement } from 'react';
import { screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import {
    adminShared,
    approvalsProps,
    areasProps,
    brandHistory,
    brandProps,
    LIGHT_PRIMARY,
    lightPrimaryPreview,
    cmsEdit,
    cmsIndex,
    cmsLegalEdit,
    districtsProps,
    feePreview,
    homeProps,
    pageOf,
    recordHistory,
    roleShow,
    rolesIndex,
    ruleDiff,
    ruleIndex,
    ruleShow,
    settingHistory,
    settingShow,
    settingsIndex,
    staffIndex,
    staffShow,
    STAFF_ROWS,
} from '@/kit/test/admin-fixtures';
import type { Login } from '@/kit/test/admin-fixtures';
import { renderKitPage } from '@/kit/test/browser-pages';
import type { Theme } from '@/kit/test/browser-pages';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import AreasIndex from '@/pages/admin/areas/index';
import BrandHistory from '@/pages/admin/brand/history';
import BrandIndex from '@/pages/admin/brand/index';
import CmsEdit from '@/pages/admin/cms/edit';
import CmsIndex from '@/pages/admin/cms/index';
import RecordHistory from '@/pages/admin/history';
import AdminHome from '@/pages/admin/home';
import RolesIndex from '@/pages/admin/roles/index';
import RoleShow from '@/pages/admin/roles/show';
import RuleSetDiff from '@/pages/admin/rule-data/diff';
import RuleDataIndex from '@/pages/admin/rule-data/index';
import RuleSetShow from '@/pages/admin/rule-data/show';
import SettingHistory from '@/pages/admin/settings/history';
import SettingsIndex from '@/pages/admin/settings/index';
import SettingShow from '@/pages/admin/settings/show';
import StaffApprovals from '@/pages/admin/staff/approvals';
import StaffIndex from '@/pages/admin/staff/index';
import StaffShow from '@/pages/admin/staff/show';
import type { RuleSetKindProp } from '@/types/admin-pages';
import type { Locale } from '@/types/ui-kit';

// ---------------------------------------------------------------- the words of the pages

const files = import.meta.glob<Record<string, string>>(
    '../../../lang/json/*/*.json',
    { eager: true, import: 'default' },
);
const dictionary: Record<Locale, Record<string, string>> = { bn: {}, en: {} };

for (const [path, words] of Object.entries(files)) {
    const locale = path.endsWith('/bn.json') ? 'bn' : 'en';
    Object.assign(dictionary[locale], words);
}

/** A word of lang/json in the page language, with its {placeholders} filled (a missing key fails). */
function w(
    locale: Locale,
    key: string,
    values: Record<string, string | number> = {},
): string {
    const text = dictionary[locale][key];

    if (text === undefined) {
        throw new Error(`No ${locale} word ${key}`);
    }

    return text.replace(/\{(\w+)\}/g, (_all, name: string) =>
        String(values[name] ?? `{${name}}`),
    );
}

/** A word as a pattern that matches it literally inside a longer name (labels with a star, a unit). */
function like(
    locale: Locale,
    key: string,
    values: Record<string, string | number> = {},
): RegExp {
    return new RegExp(
        w(locale, key, values).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'),
    );
}

// ---------------------------------------------------------------- router and fetch fakes

// The router methods are vi.fn() mocks (browser-setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const routerGet = vi.mocked(router).get;
// oxlint-disable-next-line typescript/unbound-method
const routerPost = vi.mocked(router).post;
// oxlint-disable-next-line typescript/unbound-method
const routerVisit = vi.mocked(router).visit;

type Options = {
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: (visit?: unknown) => void;
    onNetworkError?: () => boolean | void;
};

afterEach(() => {
    routerGet.mockReset();
    routerPost.mockReset();
    routerVisit.mockReset();
    vi.unstubAllGlobals();
});

/** Every write (post or visit) answers "a fresh second step is needed" (the step-up dialog opens). */
function writesAskStepUp() {
    // Inertia answers a visit later, never inside the call (a page sets its busy flag after run()).
    const answer = (options?: Options) =>
        setTimeout(() => {
            options?.onSuccess?.({
                props: { problem: { code: 'step_up_required' } },
            });
            options?.onFinish?.();
        }, 0);
    routerPost.mockImplementation((_url, _data, options) =>
        answer(options as Options),
    );
    routerVisit.mockImplementation((_url, options) =>
        answer(options as Options),
    );
}

/** Every write comes back refused by the server with these field words (422, Inertia errors). */
function writesRefused(errors: Record<string, string>) {
    const answer = (options?: Options) =>
        setTimeout(() => {
            options?.onError?.(errors);
            options?.onFinish?.();
        }, 0);
    routerPost.mockImplementation((_url, _data, options) =>
        answer(options as Options),
    );
    routerVisit.mockImplementation((_url, options) =>
        answer(options as Options),
    );
}

/** The next list change fails on the network (the table's "could not load" state). */
async function listFails() {
    routerGet.mockImplementation((_url, _data, options) => {
        setTimeout(() => {
            (options as Options | undefined)?.onNetworkError?.();
            (options as Options | undefined)?.onFinish?.();
        }, 0);
    });
    const pager = [...document.querySelectorAll('main nav')].at(-1);
    const buttons = pager ? [...pager.querySelectorAll('button')] : [];
    const next = buttons.at(-1);

    if (!next) {
        throw new Error('No pager to change the list with');
    }

    await userEvent.click(next);
}

/** fetch answers JSON with this body (the setting and brand previews). */
function fetchAnswers(body: unknown, status = 200) {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => new Response(JSON.stringify(body), { status })),
    );
}

// ---------------------------------------------------------------- the screenshot table

type Shot = {
    /** Figma frame code (frames.md), or HISTORY for the record history page (no frame). */
    frame: string;
    state?: string;
    /** A main state: bn and en, Light and Night, and 130 % text. Otherwise bn and en, Light. */
    main?: boolean;
    login?: Login;
    url: string;
    errors?: (locale: Locale) => Record<string, string>;
    render: (locale: Locale) => ReactElement;
    /** Brings the page to the state after it rendered (clicks, typing). */
    after?: (locale: Locale) => Promise<void>;
};

const rule = (
    kind: RuleSetKindProp,
    frame: string,
    url: string,
    state?: string,
): Shot => ({
    frame,
    state,
    main: true,
    url,
    render: () => <RuleDataIndex {...ruleIndex(kind)} />,
});

const shots: Shot[] = [
    // AD-03 role home, one per focus (decision 46: ADM, OPS, CE, ML)
    ...(['ADM', 'OPS', 'CE', 'ML'] as const).map((login): Shot => ({
        frame: 'AD-03',
        state: login.toLowerCase(),
        main: true,
        login,
        url: '/admin',
        render: (locale) => <AdminHome {...homeProps(login, locale)} />,
    })),
    // AD-07 roles and one permission set
    {
        frame: 'AD-07',
        main: true,
        url: '/admin/roles',
        render: () => <RolesIndex {...rolesIndex()} />,
    },
    {
        frame: 'AD-07',
        state: 'role',
        main: true,
        url: '/admin/roles/r-ops',
        render: () => <RoleShow {...roleShow('OPS')} />,
    },
    {
        frame: 'AD-07',
        state: 'fixed',
        url: '/admin/roles/r-adm',
        render: () => <RoleShow {...roleShow('ADM')} />,
    },
    {
        frame: 'AD-07',
        state: 'no-health',
        url: '/admin/roles/r-ce',
        render: () => <RoleShow {...roleShow('CE')} />,
    },
    {
        frame: 'AD-07',
        state: 'refused',
        url: '/admin/roles',
        render: () => <RolesIndex {...rolesIndex()} />,
        after: async (locale) => {
            writesRefused({
                code: w(locale, 'admin_access.problem.code_taken'),
            });
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, 'admin_roles.duplicate'),
                }),
            );
            const dialog = await screen.findByRole('dialog');
            await userEvent.type(
                within(dialog).getByLabelText(
                    like(locale, 'admin_roles.duplicate.code'),
                ),
                'OPS',
            );
            await userEvent.type(
                within(dialog).getByLabelText(
                    like(locale, 'admin_roles.duplicate.name_en'),
                ),
                'Night operations',
            );
            await userEvent.type(
                within(dialog).getByLabelText(
                    like(locale, 'admin_roles.duplicate.name_bn'),
                ),
                'রাতের অপারেশনস',
            );
            await userEvent.type(
                within(dialog).getByLabelText(
                    like(locale, 'admin_common.reason.label'),
                ),
                'A night shift team.',
            );
            await userEvent.click(
                within(dialog).getByRole('button', {
                    name: w(locale, 'admin_roles.duplicate.submit'),
                }),
            );
            await within(dialog).findByText(
                w(locale, 'admin_access.problem.code_taken'),
            );
        },
    },
    {
        frame: 'AD-07',
        state: 'stale',
        url: '/admin/roles/r-ops',
        errors: (locale) => ({
            stale_write: w(locale, 'common.errors.stale_write'),
        }),
        render: () => <RoleShow {...roleShow('OPS')} />,
    },
    {
        frame: 'AD-07',
        state: 'step-up',
        url: '/admin/roles/r-ops',
        render: () => <RoleShow {...roleShow('OPS')} />,
        after: async (locale) => {
            writesAskStepUp();
            await userEvent.click(
                screen.getByRole('checkbox', {
                    name: like(locale, 'permissions.settings.edit'),
                }),
            );
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, 'admin_roles.save'),
                }),
            );
            const confirm = await screen.findByRole('alertdialog');
            await userEvent.type(
                within(confirm).getByRole('textbox'),
                'Operations change the business settings for the launch week.',
            );
            await userEvent.click(
                within(confirm).getByRole('button', {
                    name: w(locale, 'admin_common.save_change'),
                }),
            );
            await expect
                .poll(() => screen.queryAllByRole('alertdialog').length)
                .toBe(1);
        },
    },
    // AD-08 staff users, one staff member, the waiting approvals
    {
        frame: 'AD-08',
        main: true,
        url: '/admin/staff',
        render: () => <StaffIndex {...staffIndex()} />,
    },
    {
        frame: 'AD-08',
        state: 'detail',
        main: true,
        url: '/admin/staff/u001',
        render: () => <StaffShow {...staffShow()} />,
    },
    {
        frame: 'AD-08',
        state: 'approvals',
        main: true,
        url: '/admin/staff-approvals',
        render: () => <StaffApprovals {...approvalsProps()} />,
    },
    {
        frame: 'AD-08',
        state: 'empty',
        url: '/admin/staff',
        render: () => (
            <StaffIndex {...staffIndex('ADM', { staff: pageOf([]) })} />
        ),
    },
    {
        frame: 'AD-08',
        state: 'error',
        url: '/admin/staff',
        render: () => (
            <StaffIndex
                {...staffIndex('ADM', {
                    staff: pageOf(STAFF_ROWS, { total: 40 }),
                })}
            />
        ),
        after: listFails,
    },
    {
        frame: 'AD-08',
        state: 'invite',
        url: '/admin/staff',
        render: () => <StaffIndex {...staffIndex()} />,
        after: async (locale) => {
            await userEvent.click(
                screen.getAllByRole('button', {
                    name: w(locale, 'admin_staff.invite'),
                })[0]!,
            );
            await screen.findByRole('dialog');
        },
    },
    {
        frame: 'AD-08',
        state: 'ops',
        login: 'OPS',
        url: '/admin/staff',
        render: () => <StaffIndex {...staffIndex('OPS')} />,
    },
    {
        frame: 'AD-08',
        state: 'approvals-empty',
        url: '/admin/staff-approvals',
        render: () => <StaffApprovals {...approvalsProps([])} />,
    },
    // AD-25 medicine rule data: versions, the editor of a draft, the compare page
    {
        ...rule('medicine_rules', 'AD-25', '/admin/rule-data/medicine-rules'),
        login: 'ML',
    },
    {
        frame: 'AD-25',
        state: 'editor',
        main: true,
        login: 'ML',
        url: '/admin/rule-data/medicine-rules/set-3',
        render: () => <RuleSetShow {...ruleShow('medicine_rules')} />,
    },
    {
        frame: 'AD-25',
        state: 'compare',
        main: true,
        login: 'ML',
        url: '/admin/rule-data/medicine-rules/set-3/diff',
        render: () => <RuleSetDiff {...ruleDiff('medicine_rules')} />,
    },
    {
        frame: 'AD-25',
        state: 'empty',
        login: 'ML',
        url: '/admin/rule-data/medicine-rules',
        render: () => (
            <RuleDataIndex
                {...ruleIndex('medicine_rules', { versions: pageOf([]) })}
            />
        ),
    },
    {
        frame: 'AD-25',
        state: 'error',
        login: 'ML',
        url: '/admin/rule-data/medicine-rules',
        render: () => (
            <RuleDataIndex
                {...ruleIndex('medicine_rules', {
                    versions: {
                        ...ruleIndex('medicine_rules').versions,
                        meta: { page: 1, limit: 20, total: 40, last_page: 2 },
                    },
                })}
            />
        ),
        after: listFails,
    },
    {
        frame: 'AD-25',
        state: 'refused',
        login: 'ML',
        url: '/admin/rule-data/medicine-rules/set-3',
        // What RuleEntryController::import sends back today (RuleSetService::importedEntries words).
        errors: () => ({
            file: '2 line(s) of the file have problems; nothing was written.',
            'line.214': 'list_tag: The selected list tag is invalid.',
            'line.377': 'This is the same entry as line 12.',
        }),
        render: () => <RuleSetShow {...ruleShow('medicine_rules')} />,
    },
    {
        frame: 'AD-25',
        state: 'review',
        login: 'ML',
        url: '/admin/rule-data/medicine-rules/set-4',
        render: () => (
            <RuleSetShow {...ruleShow('medicine_rules', 'in_review')} />
        ),
    },
    {
        frame: 'AD-25',
        state: 'step-up',
        login: 'ML',
        url: '/admin/rule-data/medicine-rules/set-4',
        render: () => (
            <RuleSetShow {...ruleShow('medicine_rules', 'in_review')} />
        ),
        after: async (locale) => {
            writesAskStepUp();
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, 'admin_rules.review.publish'),
                }),
            );
            const confirm = await screen.findByRole('alertdialog');
            await userEvent.click(
                within(confirm).getByRole('button', {
                    name: w(locale, 'admin_rules.review.publish'),
                }),
            );
            await expect
                .poll(() =>
                    screen
                        .queryAllByRole('alertdialog')
                        .some((one) =>
                            one.textContent?.includes(
                                w(locale, 'auth.confirm_it_is_you'),
                            ),
                        ),
                )
                .toBe(true);
        },
    },
    // AD-26 danger signs, AD-27 critical values
    {
        ...rule('danger_signs', 'AD-26', '/admin/rule-data/danger-signs'),
        login: 'ML',
    },
    {
        frame: 'AD-26',
        state: 'editor',
        login: 'ML',
        url: '/admin/rule-data/danger-signs/set-3',
        render: () => <RuleSetShow {...ruleShow('danger_signs')} />,
    },
    {
        frame: 'AD-26',
        state: 'refused',
        login: 'ML',
        url: '/admin/rule-data/danger-signs/set-3',
        // What the server sends today for an entry with no Bangla label (Laravel's required rule on
        // the column key, under values.<column>, RuleEntryController::attempt).
        errors: (locale) => ({
            'values.label_bn':
                locale === 'bn'
                    ? 'label bn দিন।'
                    : 'The label bn field is required.',
        }),
        render: () => <RuleSetShow {...ruleShow('danger_signs')} />,
        after: async (locale) => {
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, 'admin_rules.entry.add'),
                }),
            );
            const sheet = await screen.findByRole('dialog');
            await userEvent.type(
                within(sheet).getByLabelText(
                    like(locale, 'admin_rules.column.danger_signs.code'),
                ),
                'one_side_weak',
            );
            await userEvent.type(
                within(sheet).getByLabelText(
                    like(locale, 'admin_rules.column.danger_signs.label_en'),
                ),
                'Sudden weakness one side',
            );
        },
    },
    {
        ...rule('critical_values', 'AD-27', '/admin/rule-data/critical-values'),
        login: 'ML',
    },
    {
        frame: 'AD-27',
        state: 'editor',
        login: 'ML',
        url: '/admin/rule-data/critical-values/set-3',
        render: () => <RuleSetShow {...ruleShow('critical_values')} />,
    },
    // AD-35 helplines and hospitals (two kinds, two menu items, decision 46 and S4-3)
    rule('helplines', 'AD-35', '/admin/rule-data/helplines', 'helplines'),
    rule('hospitals', 'AD-35', '/admin/rule-data/hospitals', 'hospitals'),
    {
        frame: 'AD-35',
        state: 'empty',
        url: '/admin/rule-data/hospitals',
        render: () => (
            <RuleDataIndex
                {...ruleIndex('hospitals', { versions: pageOf([]) })}
            />
        ),
    },
    {
        frame: 'AD-35',
        state: 'editor',
        url: '/admin/rule-data/hospitals/set-3',
        render: () => <RuleSetShow {...ruleShow('hospitals')} />,
    },
    // AD-32 settings: the list, one setting's editor, its history
    {
        frame: 'AD-32',
        main: true,
        url: '/admin/settings',
        render: () => <SettingsIndex {...settingsIndex('ADM')} />,
    },
    {
        frame: 'AD-32',
        state: 'editor',
        main: true,
        url: '/admin/settings/payments.platform_fee_bp',
        render: () => <SettingShow {...settingShow()} />,
    },
    {
        frame: 'AD-32',
        state: 'history',
        main: true,
        url: '/admin/settings/payments.platform_fee_bp/history',
        render: () => <SettingHistory {...settingHistory()} />,
    },
    {
        frame: 'AD-32',
        state: 'ce',
        login: 'CE',
        url: '/admin/settings',
        render: () => <SettingsIndex {...settingsIndex('CE')} />,
    },
    {
        frame: 'AD-32',
        state: 'fin',
        login: 'FIN',
        url: '/admin/settings',
        render: () => <SettingsIndex {...settingsIndex('FIN')} />,
    },
    {
        frame: 'AD-32',
        state: 'fin-editor',
        login: 'FIN',
        url: '/admin/settings/payments.platform_fee_bp',
        render: () => (
            <SettingShow
                {...settingShow({
                    canEdit: false,
                    scheduled: settingShow().scheduled.map((one) => ({
                        ...one,
                        cancelUrl: null,
                    })),
                    overrides: settingShow().overrides.map((one) => ({
                        ...one,
                        clearUrl: null,
                    })),
                    actions: {
                        ...settingShow().actions,
                        preview: null,
                        save: null,
                    },
                })}
            />
        ),
    },
    // AD-33 the change confirm (the editor with the confirm open)
    {
        frame: 'AD-33',
        main: true,
        url: '/admin/settings/payments.platform_fee_bp',
        render: () => <SettingShow {...settingShow()} />,
        after: async (locale) => {
            fetchAnswers(feePreview());
            await openFeeConfirm(locale);
        },
    },
    {
        frame: 'AD-33',
        state: 'refused',
        url: '/admin/settings/payments.platform_fee_bp',
        render: () => <SettingShow {...settingShow()} />,
        after: async (locale) => {
            // The preview's words today (SettingsService::preview, "<key> <problem>").
            const problem =
                'payments.platform_fee_bp must be at most 10000 (100%)';
            fetchAnswers(feePreview({ value: 12000, problems: [problem] }));
            const box = screen.getByRole('textbox', {
                name: like(locale, 'admin_settings.editor.value'),
            });
            await userEvent.clear(box);
            await userEvent.type(box, '120');
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, 'admin_settings.check'),
                }),
            );
            await screen.findByText(problem);
        },
    },
    {
        frame: 'AD-33',
        state: 'no-reason',
        url: '/admin/settings/payments.platform_fee_bp',
        render: () => <SettingShow {...settingShow()} />,
        after: async (locale) => {
            fetchAnswers(feePreview());
            const dialog = await openFeeConfirm(locale);
            expect(
                within(dialog).getByRole('button', {
                    name: w(locale, 'admin_common.save_change'),
                }),
            ).toBeDisabled();
        },
    },
    {
        frame: 'AD-33',
        state: 'stale',
        url: '/admin/settings/payments.platform_fee_bp',
        errors: (locale) => ({
            stale_write: w(locale, 'common.errors.stale_write'),
        }),
        render: () => <SettingShow {...settingShow()} />,
    },
    {
        frame: 'AD-33',
        state: 'step-up',
        url: '/admin/settings/payments.platform_fee_bp',
        render: () => <SettingShow {...settingShow()} />,
        after: async (locale) => {
            fetchAnswers(feePreview());
            writesAskStepUp();
            const dialog = await openFeeConfirm(locale);
            await userEvent.type(
                within(dialog).getByRole('textbox', {
                    name: like(locale, 'admin_common.reason.label'),
                }),
                'Launch offer for Barguna, agreed with the owner on 04/12/2026.',
            );
            await userEvent.click(
                within(dialog).getByRole('button', {
                    name: w(locale, 'admin_common.save_change'),
                }),
            );
            await expect
                .poll(() =>
                    screen
                        .queryAllByRole('alertdialog')
                        .some((one) =>
                            one.textContent?.includes(
                                w(locale, 'auth.confirm_it_is_you'),
                            ),
                        ),
                )
                .toBe(true);
        },
    },
    // AD-34 coverage areas
    {
        frame: 'AD-34',
        main: true,
        url: '/admin/areas/d1/children',
        render: () => <AreasIndex {...areasProps()} />,
    },
    {
        frame: 'AD-34',
        state: 'districts',
        url: '/admin/areas/v1/children',
        render: () => <AreasIndex {...districtsProps()} />,
    },
    {
        frame: 'AD-34',
        state: 'empty',
        url: '/admin/areas',
        render: () => (
            <AreasIndex {...areasProps({ nodes: [], parent: null })} />
        ),
    },
    // AD-38 brand and its history
    {
        frame: 'AD-38',
        main: true,
        url: '/admin/brand',
        render: () => <BrandIndex {...brandProps()} />,
    },
    {
        frame: 'AD-38',
        state: 'history',
        main: true,
        url: '/admin/brand/history',
        render: () => <BrandHistory {...brandHistory()} />,
    },
    {
        frame: 'AD-38',
        state: 'contrast',
        url: '/admin/brand',
        render: () => <BrandIndex {...brandProps()} />,
        // The admin types a light primary; the preview answer repaints the preview and fails two pairs.
        after: async (locale) => {
            fetchAnswers(lightPrimaryPreview());
            const box = screen.getByRole('textbox', { name: /^primary/ });
            await userEvent.clear(box);
            await userEvent.type(box, LIGHT_PRIMARY);
            await screen.findByText(w(locale, 'admin_brand.contrast.save_off'));
        },
    },
    {
        frame: 'AD-38',
        state: 'stale',
        url: '/admin/brand',
        errors: (locale) => ({
            stale_write: w(locale, 'common.errors.stale_write'),
        }),
        render: () => <BrandIndex {...brandProps()} />,
    },
    // AD-39 pages, AD-40 blog, and the editor
    {
        frame: 'AD-39',
        main: true,
        login: 'CE',
        url: '/admin/cms/pages',
        render: () => <CmsIndex {...cmsIndex('pages')} />,
    },
    {
        frame: 'AD-39',
        state: 'editor',
        main: true,
        login: 'CE',
        url: '/admin/cms/entries/e8',
        render: () => <CmsEdit {...cmsLegalEdit()} />,
    },
    {
        frame: 'AD-39',
        state: 'empty',
        login: 'CE',
        url: '/admin/cms/pages',
        render: () => (
            <CmsIndex {...cmsIndex('pages', { entries: pageOf([]) })} />
        ),
    },
    {
        frame: 'AD-39',
        state: 'refused',
        login: 'CE',
        url: '/admin/cms/pages',
        render: () => <CmsIndex {...cmsIndex('pages')} />,
        after: async (locale) => {
            writesRefused({ slug: w(locale, 'admin_cms.error.slug_taken') });
            await userEvent.click(
                screen.getAllByRole('button', {
                    name: w(locale, 'admin_cms.new.button_pages'),
                })[0]!,
            );
            const dialog = await screen.findByRole('dialog');
            await userEvent.type(
                within(dialog).getByLabelText(
                    like(locale, 'admin_cms.new.slug'),
                ),
                'about',
            );
            await userEvent.type(
                within(dialog).getByLabelText(
                    like(locale, 'admin_cms.new.title_bn'),
                ),
                'আমাদের কথা',
            );
            await userEvent.type(
                within(dialog).getByLabelText(
                    like(locale, 'admin_cms.new.title_en'),
                ),
                'About us',
            );
            await userEvent.keyboard('{Enter}');
            await within(dialog).findByText(
                w(locale, 'admin_cms.error.slug_taken'),
            );
        },
    },
    {
        frame: 'AD-40',
        main: true,
        login: 'CE',
        url: '/admin/cms/posts',
        render: () => <CmsIndex {...cmsIndex('posts')} />,
    },
    {
        frame: 'AD-40',
        state: 'editor',
        main: true,
        login: 'CE',
        url: '/admin/cms/entries/p3',
        render: () => <CmsEdit {...cmsEdit()} />,
    },
    {
        frame: 'AD-40',
        state: 'empty',
        login: 'CE',
        url: '/admin/cms/posts',
        render: () => (
            <CmsIndex {...cmsIndex('posts', { entries: pageOf([]) })} />
        ),
    },
    // The record history page (decision 48; no Figma frame)
    {
        frame: 'HISTORY',
        main: true,
        url: '/admin/roles/r-ops/history',
        render: () => <RecordHistory {...recordHistory()} />,
    },
    {
        frame: 'HISTORY',
        state: 'empty',
        url: '/admin/roles/r-ops/history',
        render: () => <RecordHistory {...recordHistory([])} />,
    },
];

/** Types 18 % into the fee editor, asks the preview, and returns the open confirm (AD-33). */
async function openFeeConfirm(locale: Locale): Promise<HTMLElement> {
    const box = screen.getByRole('textbox', {
        name: like(locale, 'admin_settings.editor.value'),
    });
    await userEvent.clear(box);
    await userEvent.type(box, '18');
    await userEvent.click(
        screen.getByRole('button', { name: w(locale, 'admin_settings.check') }),
    );

    return screen.findByRole('alertdialog');
}

type Run = {
    shot: Shot;
    locale: Locale;
    theme: Theme;
    largeText: boolean;
    width: number;
    name: string;
};

function nameOf(
    shot: Shot,
    width: number,
    locale: Locale,
    theme: Theme,
    largeText: boolean,
): string {
    return [
        shot.frame,
        String(width),
        locale,
        ...(theme === 'dark' ? ['night'] : []),
        ...(largeText ? ['text130'] : []),
        ...(shot.state ? [shot.state] : []),
    ].join('-');
}

const runs: Run[] = shots.flatMap((shot) =>
    (['bn', 'en'] as const).flatMap((locale) => {
        const looks: { theme: Theme; largeText: boolean }[] = shot.main
            ? [
                  { theme: 'light', largeText: false },
                  { theme: 'dark', largeText: false },
                  { theme: 'light', largeText: true },
              ]
            : [{ theme: 'light', largeText: false }];

        return looks.map(({ theme, largeText }) => ({
            shot,
            locale,
            theme,
            largeText,
            width: 1440,
            name: `${nameOf(shot, 1440, locale, theme, largeText)}.png`,
        }));
    }),
);

describe('WP-09 pages beside their Figma frames', () => {
    it.each(runs)(
        '$name fits its width and is shot',
        async ({ shot, locale, theme, largeText, width, name }) => {
            await page.viewport(width, 900);
            await renderKitPage(shot.render(locale), {
                locale,
                theme,
                largeText,
                url: shot.url,
                props: adminShared(shot.login ?? 'ADM', {
                    errors: shot.errors?.(locale) ?? {},
                }),
            });
            await shot.after?.(locale);

            expectFits(width);
            await shoot(name, width, 'wp-09');
        },
    );
});

describe('WP-09 at 360 (CR-15)', () => {
    it.each(
        (['bn', 'en'] as const).flatMap((locale) => [
            { locale, drawer: false, name: `AD-03-360-${locale}-adm.png` },
            { locale, drawer: true, name: `AD-03-360-${locale}-drawer.png` },
        ]),
    )('$name fits its width and is shot', async ({ locale, drawer, name }) => {
        await page.viewport(360, 780);
        await renderKitPage(<AdminHome {...homeProps('ADM', locale)} />, {
            locale,
            url: '/admin',
            props: adminShared('ADM'),
        });

        if (drawer) {
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, 'nav.menu.open'),
                }),
            );
            await screen.findByRole('dialog');
        }

        expectFits(360);
        await shoot(name, 360, 'wp-09');
    });

    // The server is away for a moment: one line and its button stand above the last preview.
    it.each(['bn', 'en'] as const)(
        'AD-38, a preview that cannot be made, %s',
        async (locale) => {
            await page.viewport(360, 780);
            await renderKitPage(<BrandIndex {...brandProps()} />, {
                locale,
                url: '/admin/brand',
                props: adminShared('ADM'),
            });
            fetchAnswers({}, 503);
            const box = screen.getByRole('textbox', { name: /^primary/ });
            await userEvent.clear(box);
            await userEvent.type(box, LIGHT_PRIMARY);
            await screen.findByText(w(locale, 'admin_brand.preview.failed'));

            const again = screen.getByRole('button', {
                name: w(locale, 'common.actions.retry'),
            });
            expect(again.getBoundingClientRect().height).toBeGreaterThan(43.5);
            expectFits(360);
            await shoot(`AD-38-360-${locale}-preview-failed.png`, 360, 'wp-09');
        },
    );
});
