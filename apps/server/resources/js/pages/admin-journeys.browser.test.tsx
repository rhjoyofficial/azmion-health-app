// plan-WP-09 Proof "Screens": the Chromium journeys of the admin pages, real keys and clicks on the
// real pages (journey 18, the stale role save, runs with the real Inertia client in
// admin-stale-save.browser.test.tsx). The browser harness has no server: each write is caught at
// the Inertia router and answered the way the server answers it (saved, "a fresh second step is
// needed", refused fields), and "the next page" is the page rendered again with the props the
// server sends after that write (kit/test/admin-fixtures.ts, typed by types/admin-pages.d.ts).
// What only the server can prove (the database, the time, the audit, the authorisation) is proven
// by the Pest test named in each journey; evidence/wp-09/screens.md, section "Journeys", lists them.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import {
    adminShared,
    BRAND_CONTRAST,
    brandHistory,
    brandProps,
    cmsEdit,
    cmsIndex,
    cmsLegalEdit,
    districtsProps,
    areasProps,
    FEE_URL,
    feePreview,
    LIGHT_PRIMARY,
    lightPrimaryPreview,
    pageOf,
    PIN_URL,
    pinLimitShow,
    roleShow,
    ruleDiff,
    ruleIndex,
    ruleShow,
    settingHistory,
    settingShow,
    settingsIndex,
    STAFF_ROWS,
    staffIndex,
} from '@/kit/test/admin-fixtures';
import type { Login } from '@/kit/test/admin-fixtures';
import { renderKitPage } from '@/kit/test/browser-pages';
import { pressByHand } from '@/kit/test/browser-hand';
import { like, w } from '@/kit/test/lang-words';
import AreasIndex from '@/pages/admin/areas/index';
import BrandHistory from '@/pages/admin/brand/history';
import BrandIndex from '@/pages/admin/brand/index';
import CmsEdit from '@/pages/admin/cms/edit';
import CmsIndex from '@/pages/admin/cms/index';
import RoleShow from '@/pages/admin/roles/show';
import RuleSetDiff from '@/pages/admin/rule-data/diff';
import RuleDataIndex from '@/pages/admin/rule-data/index';
import RuleSetShow from '@/pages/admin/rule-data/show';
import SettingHistory from '@/pages/admin/settings/history';
import SettingsIndex from '@/pages/admin/settings/index';
import SettingShow from '@/pages/admin/settings/show';
import StaffIndex from '@/pages/admin/staff/index';
import type {
    CmsEditPageProps,
    SettingLevel,
    SettingShowPageProps,
} from '@/types/admin-pages';
import type { ReactElement } from 'react';

/** Where a window has just stood, a press within half a second is no press. */
const clickByHand = (element: Element) =>
    pressByHand(page.elementLocator(element));

// ---------------------------------------------------------------- the server, played at the router

// The router methods are vi.fn() mocks (browser-setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const routerPost = vi.mocked(router).post;
// oxlint-disable-next-line typescript/unbound-method
const routerVisit = vi.mocked(router).visit;

type Options = {
    method?: string;
    data?: unknown;
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: (visit?: unknown) => void;
};
type Sent = { method: string; url: string; data: Record<string, unknown> };
/** How the server answers one write: saved, "a fresh second step is needed", or refused fields. */
type Reply = 'ok' | 'step-up' | { errors: Record<string, string> };

let sent: Sent[] = [];

afterEach(() => {
    routerPost.mockReset();
    routerVisit.mockReset();
    vi.unstubAllGlobals();
    sent = [];
});

/**
 * Catches every write and answers it later, as Inertia does (a page sets its busy flag after the
 * call). `reply` gets the write and how many times this method and address were sent so far, `props`
 * are the props of the page that comes back.
 */
function server(
    reply: (call: Sent, nth: number) => Reply = () => 'ok',
    props: Record<string, unknown> = {},
) {
    const answer = (call: Sent, options?: Options) => {
        sent.push(call);
        const nth = sent.filter(
            (one) => one.method === call.method && one.url === call.url,
        ).length;
        const result = reply(call, nth);

        setTimeout(() => {
            if (result === 'step-up') {
                options?.onSuccess?.({
                    props: { ...props, problem: { code: 'step_up_required' } },
                });
            } else if (typeof result === 'object') {
                options?.onError?.(result.errors);
            } else {
                options?.onSuccess?.({ props: { ...props, problem: null } });
            }
            options?.onFinish?.();
        }, 0);
    };

    routerPost.mockImplementation((url, data, options) =>
        answer(
            {
                method: 'POST',
                url: address(url),
                data: (data ?? {}) as Record<string, unknown>,
            },
            options as Options,
        ),
    );
    routerVisit.mockImplementation((url, options) => {
        const visit = (options ?? {}) as Options;
        answer(
            {
                method: (visit.method ?? 'get').toUpperCase(),
                url: address(url),
                data: (visit.data ?? {}) as Record<string, unknown>,
            },
            visit,
        );
    });
}

/** The address of a router call (a string, a URL or a Wayfinder pair). */
function address(url: unknown): string {
    if (typeof url === 'string') {
        return url;
    }

    if (url instanceof URL) {
        return url.pathname;
    }

    return (url as { url: string }).url;
}

/** The writes so far as "METHOD /address". */
const calls = () => sent.map(({ method, url }) => `${method} ${url}`);

/** The first sent write to this address and method. */
function sentTo(method: string, url: string): Sent {
    const found = sent.find((one) => one.method === method && one.url === url);

    if (!found) {
        throw new Error(
            `Nothing sent: ${method} ${url} (sent ${calls().join(', ')})`,
        );
    }

    return found;
}

/** The address of a fetch call. */
function fetched(input: RequestInfo | URL): string {
    if (typeof input === 'string') {
        return input;
    }

    return input instanceof URL ? input.href : input.url;
}

/** fetch (the previews, the scope search, the picture upload) answers by address. */
function fetchAnswers(route: (url: string) => unknown) {
    vi.stubGlobal(
        'fetch',
        vi.fn(
            async (input: RequestInfo | URL) =>
                new Response(JSON.stringify(route(fetched(input))), {
                    status: 200,
                }),
        ),
    );
}

// ---------------------------------------------------------------- pages and dialogs

/** Opens a page for this login as a full page load (the shared props of the server). */
async function open(
    element: ReactElement,
    url: string,
    login: Login = 'ADM',
    errors: Record<string, string> = {},
    cssVars: Record<string, string> = {},
) {
    await page.viewport(1440, 900);

    return renderKitPage(element, {
        locale: 'en',
        url,
        cssVars,
        props: adminShared(login, { errors }),
    });
}

/** The next page load: the old page goes, the new one comes with the server's props. */
async function next(
    view: { unmount: () => void },
    element: ReactElement,
    url: string,
    login: Login = 'ADM',
    errors: Record<string, string> = {},
    cssVars: Record<string, string> = {},
) {
    view.unmount();

    return open(element, url, login, errors, cssVars);
}

/** Types a reason into the open confirm and presses its button. */
/** A closing dialog hides the page from the accessibility tree until its exit animation ends. */
async function dialogGone() {
    await expect.poll(() => screen.queryByRole('alertdialog')).toBeNull();
}

async function confirmWithReason(
    button: string,
    reason = 'Agreed with the owner today.',
) {
    const dialog = await screen.findByRole('alertdialog');
    await userEvent.type(
        within(dialog).getByRole('textbox', {
            name: like('en', 'admin_common.reason.label'),
        }),
        reason,
    );
    await clickByHand(within(dialog).getByRole('button', { name: button }));
}

/** The step-up dialog opened ("Confirm it is you"): the PIN goes to the step-up address. */
async function giveThePin(pin = '135790') {
    await expect
        .poll(() =>
            screen
                .queryAllByRole('alertdialog')
                .find((one) =>
                    one.textContent?.includes(
                        w('en', 'auth.confirm_it_is_you'),
                    ),
                ),
        )
        .toBeTruthy();
    const dialog = screen
        .getAllByRole('alertdialog')
        .find((one) =>
            one.textContent?.includes(w('en', 'auth.confirm_it_is_you')),
        )!;
    await clickByHand(within(dialog).getByLabelText(/Enter your PIN/));
    await userEvent.keyboard(pin);
}

/** Types a value into the setting editor and asks the preview: the change confirm opens. */
async function checkValue(text: string) {
    const box = screen.getByRole('textbox', {
        name: like('en', 'admin_settings.editor.value'),
    });
    await userEvent.clear(box);
    await userEvent.type(box, text);
    await clickByHand(
        screen.getByRole('button', { name: w('en', 'admin_settings.check') }),
    );
    await screen.findByRole('alertdialog');
}

const checkbox = (key: string) =>
    screen.getByRole('checkbox', { name: like('en', `permissions.${key}`) });

// ---------------------------------------------------------------- an area setting (low-data mode)

const LOW = '/admin/settings/low_data.default_on';

/** AD-32 editor of a setting with an area scope (catalogue: low_data.default_on, global and area). */
function lowDataShow(overrides: SettingLevel[] = []): SettingShowPageProps {
    return settingShow({
        definition: {
            key: 'low_data.default_on',
            label: {
                bn: w('bn', 'settings_catalogue.low_data.default_on.label'),
                en: w('en', 'settings_catalogue.low_data.default_on.label'),
            },
            description: {
                bn: w(
                    'bn',
                    'settings_catalogue.low_data.default_on.description',
                ),
                en: w(
                    'en',
                    'settings_catalogue.low_data.default_on.description',
                ),
            },
            type: 'bool',
            min: null,
            max: null,
            allowed: null,
            scopes: ['global', 'area'],
            effect: 'now',
            sensitive: false,
            needsStepUp: false,
            stepUpClass: 'none',
            default: false,
        },
        global: {
            scope: 'global',
            scopeId: null,
            scopeLabel: null,
            value: false,
            isCleared: false,
            expectedVersion: 1,
            clearUrl: null,
        },
        overrides,
        scheduled: [],
        write: { stepUp: false },
        actions: {
            preview: `${LOW}/preview`,
            save: LOW,
            history: `${LOW}/history`,
            scopeTargets: { area: '/admin/settings/scope-targets/area' },
            back: '/admin/settings',
        },
    });
}

// ---------------------------------------------------------------- the journeys

describe('WP-09 journeys in Chromium (plan-WP-09 Proof "Screens")', () => {
    it('1. ADM changes a money setting and is asked for the PIN, sees the change in the history, and uses an old value again', async () => {
        fetchAnswers(() => feePreview());
        server((call, nth) =>
            call.url === FEE_URL && nth === 1 ? 'step-up' : 'ok',
        );
        const view = await open(<SettingShow {...settingShow()} />, FEE_URL);

        await checkValue('18');
        await confirmWithReason(w('en', 'admin_common.save_change'));
        await giveThePin();

        await expect
            .poll(calls)
            .toEqual([
                `PUT ${FEE_URL}`,
                'POST /admin/step-up',
                `PUT ${FEE_URL}`,
            ]);
        expect(sent[0]?.data).toMatchObject({
            value: 1800,
            scope: 'global',
            expectedVersion: 4,
            reason: 'Agreed with the owner today.',
        });
        expect(sent[1]?.data).toEqual({ pin: '135790' });
        expect(sent[2]?.data).toEqual(sent[0]?.data);

        // The history: newest first, the reason, and "Use this value again" on an older value.
        const history = await next(
            view,
            <SettingHistory {...settingHistory()} />,
            `${FEE_URL}/history`,
        );
        expect(
            screen.getByText(
                'Launch offer for Barguna, agreed with the owner on 04/12/2026.',
            ),
        ).toBeVisible();
        const useAgain = screen.getAllByRole('link', {
            name: w('en', 'admin_settings.use_again'),
        });
        expect(useAgain.map((link) => link.getAttribute('href'))).toContain(
            `${FEE_URL}?use=h1`,
        );

        // The editor opened from it starts with that value (prefill 18 %) and saves it back.
        sent = [];
        await next(
            history,
            <SettingShow {...settingShow({ prefill: 1800 })} />,
            FEE_URL,
        );
        expect(
            screen.getByRole('textbox', {
                name: like('en', 'admin_settings.editor.value'),
            }),
        ).toHaveValue('18.00');
        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'admin_settings.check'),
            }),
        );
        await confirmWithReason(
            w('en', 'admin_common.save_change'),
            'Back to the launch rate.',
        );
        await expect.poll(calls).toEqual([`PUT ${FEE_URL}`]);
        expect(sent[0]?.data).toMatchObject({
            value: 1800,
            reason: 'Back to the launch rate.',
        });
    });

    it('2. ADM schedules a change, cancels it, makes another change; the history marks the cancelled one', async () => {
        fetchAnswers(() => feePreview());
        server();
        const view = await open(<SettingShow {...settingShow()} />, FEE_URL);

        // Schedule 22 % for 1 February 2027, 09:00 Dhaka.
        await clickByHand(
            screen.getByRole('checkbox', {
                name: w('en', 'admin_settings.schedule'),
            }),
        );
        await userEvent.type(
            screen.getByRole('textbox', {
                name: like('en', 'admin_settings.schedule.date'),
            }),
            '01/02/2027',
        );
        await userEvent.type(
            screen.getByRole('textbox', {
                name: like('en', 'admin_settings.schedule.time'),
            }),
            '09:00',
        );
        await checkValue('22');
        await confirmWithReason(
            w('en', 'admin_common.save_change'),
            'February rate.',
        );
        await expect.poll(calls).toEqual([`PUT ${FEE_URL}`]);
        expect(String(sentTo('PUT', FEE_URL).data.effectiveFrom)).toMatch(
            /^2027-02-01 09:00/,
        );

        // Cancel the change already scheduled for January (c1).
        await dialogGone();
        await clickByHand(
            screen.getByRole('button', {
                name: like('en', 'admin_settings.cancel_scheduled'),
            }),
        );
        await confirmWithReason(
            w('en', 'admin_settings.cancel_scheduled'),
            'The January rate is not agreed yet.',
        );
        await expect
            .poll(calls)
            .toEqual([`PUT ${FEE_URL}`, `POST ${FEE_URL}/scheduled/c1/cancel`]);
        expect(sent[1]?.data).toEqual({
            reason: 'The January rate is not agreed yet.',
            expectedVersion: 4,
        });

        // Another change, now (no schedule).
        await dialogGone();
        await clickByHand(
            screen.getByRole('checkbox', {
                name: w('en', 'admin_settings.schedule'),
            }),
        );
        await checkValue('19');
        await confirmWithReason(
            w('en', 'admin_common.save_change'),
            'December rate.',
        );
        await expect.poll(() => sent.length).toBe(3);
        expect(sent[2]?.data).toMatchObject({
            value: 1900,
            effectiveFrom: null,
        });

        // The history shows the cancel and marks the cancelled value; it never comes back
        // (SettingsCancelTest: read after the instant gives the value set now).
        await next(
            view,
            <SettingHistory {...settingHistory()} />,
            `${FEE_URL}/history`,
        );
        expect(
            screen.getByText('The January rate is not agreed yet.'),
        ).toBeVisible();
        expect(screen.getAllByText(/Cancelled/).length).toBeGreaterThan(0);
    });

    it('3. ADM adds an area override and removes it', async () => {
        fetchAnswers((url) =>
            url.includes('/scope-targets/area')
                ? { data: [{ id: 'd1', label: 'Barguna (district)' }] }
                : {
                      value: true,
                      effect: 'now',
                      effectiveFrom: '2026-12-20T10:00:00+06:00',
                      problems: [],
                      warnings: [],
                  },
        );
        server();
        const view = await open(<SettingShow {...lowDataShow()} />, LOW);

        await userEvent.selectOptions(
            screen.getByRole('combobox', {
                name: w('en', 'admin_settings.editor.scope'),
            }),
            'area',
        );
        await userEvent.type(
            screen.getByRole('searchbox', {
                name: like('en', 'admin_settings.editor.find'),
            }),
            'Barg',
        );
        await clickByHand(
            await screen.findByRole('button', { name: 'Barguna (district)' }),
        );
        await clickByHand(
            screen.getByRole('switch', {
                name: like('en', 'admin_settings.editor.value'),
            }),
        );
        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'admin_settings.check'),
            }),
        );
        await confirmWithReason(
            w('en', 'admin_common.save_change'),
            'Slow network in Barguna.',
        );
        await expect.poll(calls).toEqual([`PUT ${LOW}`]);
        expect(sent[0]?.data).toMatchObject({
            value: true,
            scope: 'area',
            scopeId: 'd1',
            expectedVersion: 0,
        });

        // The next page lists the override; remove it with a reason.
        const override: SettingLevel = {
            scope: 'area',
            scopeId: 'd1',
            scopeLabel: 'Barguna (district)',
            value: true,
            isCleared: false,
            expectedVersion: 1,
            clearUrl: `${LOW}/overrides/area/d1`,
        };
        await next(view, <SettingShow {...lowDataShow([override])} />, LOW);
        expect(
            screen.getByText(w('en', 'admin_settings.override.area')),
        ).toBeVisible();
        await clickByHand(
            screen.getByRole('button', {
                name: /Remove override Barguna \(district\)/,
            }),
        );
        await confirmWithReason(
            w('en', 'admin_settings.remove_override'),
            'The network is fixed.',
        );
        await expect
            .poll(() => calls().at(-1))
            .toBe(`DELETE ${LOW}/overrides/area/d1`);
        expect(sent.at(-1)?.data).toEqual({
            expectedVersion: 1,
            reason: 'The network is fixed.',
        });
    });

    it('4. ADM changes a PIN limit and is asked for the PIN', async () => {
        fetchAnswers(() => feePreview({ value: 6, effect: 'now' }));
        server((call, nth) =>
            call.url === PIN_URL && nth === 1 ? 'step-up' : 'ok',
        );
        await open(<SettingShow {...pinLimitShow()} />, PIN_URL);

        await checkValue('6');
        await confirmWithReason(
            w('en', 'admin_common.save_change'),
            'Fewer lockouts at the clinic.',
        );
        await giveThePin();

        await expect
            .poll(calls)
            .toEqual([
                `PUT ${PIN_URL}`,
                'POST /admin/step-up',
                `PUT ${PIN_URL}`,
            ]);
        expect(sent[0]?.data).toMatchObject({ value: 6, expectedVersion: 1 });
    });

    it('5. FIN sees the money settings read-only, with no Save', async () => {
        const view = await open(
            <SettingsIndex {...settingsIndex('FIN')} />,
            '/admin/settings',
            'FIN',
        );
        // The name shows as the row link and in the key line.
        expect(
            screen.getAllByText(
                w('en', 'settings_catalogue.payments.platform_fee_bp.label'),
            ).length,
        ).toBeGreaterThan(0);

        const readOnly = settingShow({
            canEdit: false,
            scheduled: settingShow().scheduled.map((one) => ({
                ...one,
                cancelUrl: null,
            })),
            overrides: settingShow().overrides.map((one) => ({
                ...one,
                clearUrl: null,
            })),
            actions: { ...settingShow().actions, preview: null, save: null },
        });
        await next(view, <SettingShow {...readOnly} />, FEE_URL, 'FIN');
        expect(
            screen.getByText(w('en', 'admin_common.not_allowed')),
        ).toBeVisible();
        expect(
            screen.queryByRole('button', {
                name: w('en', 'admin_settings.check'),
            }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', {
                name: like('en', 'admin_settings.cancel_scheduled'),
            }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', {
                name: like('en', 'admin_settings.remove_override'),
            }),
        ).toBeNull();
        expect(
            screen.queryByRole('textbox', {
                name: like('en', 'admin_settings.editor.value'),
            }),
        ).toBeNull();
    });

    it('6. CE sees only coverage.outside_text among the settings, and the content menu', async () => {
        await open(
            <SettingsIndex {...settingsIndex('CE')} />,
            '/admin/settings',
            'CE',
        );

        const rows = within(screen.getByRole('table')).getAllByRole('row');
        // The header row and one setting.
        expect(rows).toHaveLength(2);
        expect(
            screen.getAllByText(
                w('en', 'settings_catalogue.coverage.outside_text.label'),
            ).length,
        ).toBeGreaterThan(0);
        expect(
            screen.getAllByText('coverage.outside_text').length,
        ).toBeGreaterThan(0);

        const menu = screen.getByRole('navigation', { name: /admin|menu/i });
        await clickByHand(
            within(menu).getByRole('button', {
                name: w('en', 'admin_nav.content'),
            }),
        );
        expect(
            within(menu).getByRole('link', {
                name: w('en', 'admin_nav.pages'),
            }),
        ).toBeVisible();
        expect(
            within(menu).getByRole('link', { name: w('en', 'admin_nav.blog') }),
        ).toBeVisible();
        expect(
            within(menu).getByRole('link', {
                name: w('en', 'admin_nav.settings_all'),
            }),
        ).toBeVisible();
        for (const hidden of [
            'admin_nav.roles',
            'admin_nav.staff',
            'admin_nav.brand',
            'admin_nav.areas',
        ]) {
            expect(
                within(menu).queryByRole('link', { name: w('en', hidden) }),
            ).toBeNull();
        }
    });

    it('7. ML drafts a version, imports a medicine CSV with two bad lines, fixes it, confirms the replace, compares, and publishes with the PIN; the Sample rules badge shows', async () => {
        server((call, nth) =>
            call.url.endsWith('/publish') && nth === 1 ? 'step-up' : 'ok',
        );
        // A new danger-sign draft.
        const index = await open(
            <RuleDataIndex {...ruleIndex('danger_signs')} />,
            '/admin/rule-data/danger-signs',
            'ML',
        );
        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'admin_rules.draft.new'),
            }),
        );
        const sheet = await screen.findByRole('dialog');
        await userEvent.type(
            within(sheet).getByLabelText(
                like('en', 'admin_rules.draft.title_label'),
            ),
            'Winter update',
        );
        await userEvent.type(
            within(sheet).getByLabelText(
                like('en', 'admin_rules.draft.note_label'),
            ),
            'Adds the winter rows.',
        );
        await clickByHand(
            within(sheet).getByRole('button', {
                name: w('en', 'admin_rules.draft.create'),
            }),
        );
        await expect
            .poll(calls)
            .toEqual(['POST /admin/rule-data/danger-signs']);
        expect(sent[0]?.data).toMatchObject({
            title: 'Winter update',
            changeNote: 'Adds the winter rows.',
        });

        // The medicine draft (3 entries): a file with two bad lines.
        sent = [];
        const at = '/admin/rule-data/medicine-rules/set-3';
        const editor = await next(
            index,
            <RuleSetShow {...ruleShow('medicine_rules')} />,
            at,
            'ML',
        );
        const importFile = async (name: string) => {
            await userEvent.upload(
                screen.getByLabelText(
                    like('en', 'admin_rules.import.file_label'),
                ),
                new File(['generic,medicine_code\n'], name, {
                    type: 'text/csv',
                }),
            );
            await clickByHand(
                screen.getByRole('button', {
                    name: w('en', 'admin_rules.import.action'),
                }),
            );
            // The draft holds entries: the replace is confirmed first.
            const replace = await screen.findByRole('alertdialog');
            await clickByHand(
                within(replace).getByRole('button', {
                    name: w('en', 'admin_rules.import.confirm'),
                }),
            );
        };
        await importFile('medicines-bad.csv');
        await expect.poll(calls).toEqual([`POST ${at}/import`]);
        expect(sent[0]?.data).toMatchObject({ confirmReplace: true });
        expect((sent[0]!.data.file as File).name).toBe('medicines-bad.csv');

        // The server sends both line problems back (RuleSetImportTest); each shows under its line.
        const problems = {
            file: '2 line(s) of the file have problems; nothing was written.',
            'line.3': 'list_tag: The selected list tag is invalid.',
            'line.4': 'This is the same entry as line 2.',
        };
        const refused = await next(
            editor,
            <RuleSetShow {...ruleShow('medicine_rules')} />,
            at,
            'ML',
            problems,
        );
        expect(
            screen.getByText(w('en', 'admin_rules.import.errors_title')),
        ).toBeVisible();
        expect(
            screen.getByText(
                w('en', 'admin_rules.import.line', {
                    n: 3,
                    problem: problems['line.3'],
                }),
            ),
        ).toBeVisible();
        expect(
            screen.getByText(
                w('en', 'admin_rules.import.line', {
                    n: 4,
                    problem: problems['line.4'],
                }),
            ),
        ).toBeVisible();

        // Fixed file, replace confirmed again.
        await importFile('medicines-fixed.csv');
        await expect.poll(() => sent.length).toBe(2);
        expect((sent[1]!.data.file as File).name).toBe('medicines-fixed.csv');
        // The save closes the replace confirm.
        await expect.poll(() => screen.queryByRole('alertdialog')).toBeNull();

        // Compare with the version in use.
        expect(
            screen.getByRole('link', { name: w('en', 'admin_rules.compare') }),
        ).toHaveAttribute('href', `${at}/diff`);
        const diff = await next(
            refused,
            <RuleSetDiff {...ruleDiff('medicine_rules')} />,
            `${at}/diff`,
            'ML',
        );
        expect(screen.getByText(/^Added \(\d+\)/)).toBeVisible();
        expect(screen.getByText(/^Changed \(\d+\)/)).toBeVisible();

        // In review: publish, the PIN, the same publish again.
        sent = [];
        const review = await next(
            diff,
            <RuleSetShow {...ruleShow('medicine_rules', 'in_review')} />,
            '/admin/rule-data/medicine-rules/set-4',
            'ML',
        );
        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'admin_rules.review.publish'),
            }),
        );
        const publish = await screen.findByRole('alertdialog');
        await clickByHand(
            within(publish).getByRole('button', {
                name: w('en', 'admin_rules.review.publish'),
            }),
        );
        await giveThePin();
        await expect
            .poll(calls)
            .toEqual([
                'POST /admin/rule-data/medicine-rules/set-4/publish',
                'POST /admin/step-up',
                'POST /admin/rule-data/medicine-rules/set-4/publish',
            ]);

        // The versions list marks the sample version.
        await next(
            review,
            <RuleDataIndex {...ruleIndex('medicine_rules')} />,
            '/admin/rule-data/medicine-rules',
            'ML',
        );
        expect(
            screen.getAllByText(w('en', 'admin_rules.sample.badge')).length,
        ).toBeGreaterThan(0);
    });

    it('8. ADM saves a brand colour and the support phone; the next page load uses them, and the brand history shows the save', async () => {
        const primary = '#0B6E66';
        fetchAnswers(() => ({ cssVars: {}, contrast: BRAND_CONTRAST }));
        server();
        const view = await open(
            <BrandIndex {...brandProps()} />,
            '/admin/brand',
        );

        const colour = screen.getByRole('textbox', { name: /^primary/ });
        await userEvent.clear(colour);
        await userEvent.type(colour, primary);
        const phone = screen.getByRole('textbox', {
            name: like('en', 'admin_brand.support_phone'),
        });
        await userEvent.clear(phone);
        await userEvent.type(phone, '01334000099');
        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'common.actions.save'),
            }),
        );
        await confirmWithReason(
            w('en', 'admin_brand.save.confirm'),
            'New brand colour.',
        );

        await expect.poll(calls).toEqual(['PUT /admin/brand']);
        expect(sent[0]?.data).toMatchObject({
            supportPhone: '01334000099',
            colourTokens: expect.objectContaining({ primary }),
            reason: 'New brand colour.',
        });

        // The next page load carries the colour in the shared brand css_vars (BrandStyleTest): the
        // whole page paints with it.
        const saved = brandProps();
        const reloaded = await next(
            view,
            <BrandIndex
                {...brandProps({
                    values: {
                        ...saved.values,
                        supportPhone: '01334000099',
                        colourTokens: { ...saved.values.colourTokens, primary },
                    },
                })}
            />,
            '/admin/brand',
            'ADM',
            {},
            { '--dorodi-primary-600': primary },
        );
        expect(
            getComputedStyle(document.documentElement)
                .getPropertyValue('--dorodi-primary-600')
                .trim(),
        ).toBe(primary);
        expect(
            getComputedStyle(screen.getByText('Book a doctor')).backgroundColor,
        ).toBe('rgb(11, 110, 102)');
        expect(
            screen.getByRole('textbox', {
                name: like('en', 'admin_brand.support_phone'),
            }),
        ).toHaveValue('01334000099');

        await next(
            reloaded,
            <BrandHistory {...brandHistory()} />,
            '/admin/brand/history',
        );
        expect(screen.getAllByRole('row').length).toBeGreaterThan(1);
    });

    it('9. a low-contrast colour cannot be saved', async () => {
        fetchAnswers(() => lightPrimaryPreview());
        server();
        await open(<BrandIndex {...brandProps()} />, '/admin/brand');

        const colour = screen.getByRole('textbox', { name: /^primary/ });
        await userEvent.clear(colour);
        await userEvent.type(colour, LIGHT_PRIMARY);
        await screen.findByText(w('en', 'admin_brand.contrast.save_off'));

        expect(
            screen.getByRole('button', {
                name: w('en', 'common.actions.save'),
            }),
        ).toBeDisabled();
        expect(sent).toEqual([]);
    });

    it('10. ADM invites a staff member, who appears in the list with the name and "Required (role)"; the invite offers no admin role', async () => {
        server();
        const view = await open(
            <StaffIndex {...staffIndex()} />,
            '/admin/staff',
        );
        await clickByHand(
            screen.getAllByRole('button', {
                name: w('en', 'admin_staff.invite'),
            })[0]!,
        );
        const sheet = await screen.findByRole('dialog');

        const roles = within(sheet)
            .getAllByRole('checkbox')
            .map(
                (one) =>
                    one.getAttribute('aria-label') ??
                    one.closest('label')?.textContent ??
                    '',
            );
        expect(
            within(sheet).queryByRole('checkbox', { name: 'Admin' }),
        ).toBeNull();
        expect(roles.length).toBeGreaterThan(0);

        await userEvent.type(
            // "Phone number" is also the start of "Phone number again": the first of the two.
            within(sheet).getAllByRole('textbox', {
                name: like('en', 'admin_staff.field.phone'),
            })[0]!,
            '1712345678',
        );
        await userEvent.type(
            within(sheet).getByRole('textbox', {
                name: like('en', 'admin_staff.field.phone_again'),
            }),
            '1712345678',
        );
        await userEvent.type(
            within(sheet).getByRole('textbox', {
                name: like('en', 'admin_staff.field.name'),
            }),
            'Farzana Akter',
        );
        await clickByHand(
            within(sheet).getByRole('checkbox', { name: 'Operations' }),
        );
        await userEvent.type(
            within(sheet).getByRole('textbox', {
                name: like('en', 'admin_common.reason.label'),
            }),
            'New night shift lead.',
        );
        await clickByHand(
            within(sheet).getByRole('button', {
                name: w('en', 'admin_staff.invite.continue'),
            }),
        );
        const confirm = await screen.findByRole('alertdialog');
        await clickByHand(
            within(confirm).getByRole('button', {
                name: w('en', 'admin_staff.invite.confirm.submit'),
            }),
        );

        await expect.poll(calls).toEqual(['POST /admin/staff/invite']);
        expect(sent[0]?.data).toMatchObject({
            displayName: 'Farzana Akter',
            roles: ['OPS'],
            reason: 'New night shift lead.',
        });
        expect(String(sent[0]?.data.phone)).toMatch(/1712345678$/);

        // The list after the invite (InviteStaffTest, AdminStaffRoutesTest).
        const invited = {
            ...STAFF_ROWS[0]!,
            userId: 'u007',
            displayName: 'Farzana Akter',
            title: null,
            phoneMasked: '*******678',
            enrolled: false,
            lastSignInAt: null,
            showUrl: '/admin/staff/u007',
        };
        await next(
            view,
            <StaffIndex
                {...staffIndex('ADM', {
                    staff: pageOf([...STAFF_ROWS, invited]),
                })}
            />,
            '/admin/staff',
        );
        const row = screen
            .getByRole('link', { name: 'Farzana Akter' })
            .closest('tr')!;
        expect(
            within(row).getByText(w('en', 'admin_staff.two_step.required')),
        ).toBeVisible();
    });

    it('11. ADM ticks a permission for OPS with the PIN; a health permission outside the role ceiling cannot be ticked', async () => {
        server((call, nth) =>
            call.url.endsWith('/permissions') && nth === 1 ? 'step-up' : 'ok',
        );
        await open(<RoleShow {...roleShow('OPS')} />, '/admin/roles/r-ops');

        expect(checkbox('vault.records.read')).toBeDisabled();
        expect(checkbox('prescriptions.prescriptions.read')).toBeDisabled();
        expect(
            screen.getAllByText(w('en', 'admin_roles.matrix.ceiling')).length,
        ).toBeGreaterThan(0);

        await clickByHand(checkbox('settings.edit'));
        await clickByHand(
            screen.getByRole('button', { name: w('en', 'admin_roles.save') }),
        );
        await confirmWithReason(
            w('en', 'admin_common.save_change'),
            'Operations run the launch settings.',
        );
        await giveThePin();

        const url = roleShow('OPS').actions.savePermissions!;
        await expect
            .poll(calls)
            .toEqual([`PUT ${url}`, 'POST /admin/step-up', `PUT ${url}`]);
        expect(sent[0]?.data).toMatchObject({
            add: ['settings.edit'],
            remove: [],
            version: 'W/"OPS-1"',
        });
    });

    it('12. the ADM role shows its set read-only', async () => {
        await open(<RoleShow {...roleShow('ADM')} />, '/admin/roles/r-adm');

        expect(
            screen.getByText(w('en', 'admin_roles.matrix.fixed')),
        ).toBeVisible();
        const boxes = screen.getAllByRole('checkbox');
        expect(boxes.length).toBeGreaterThan(0);
        for (const box of boxes) {
            expect(box).toBeDisabled();
        }
        expect(
            screen.queryByRole('button', { name: w('en', 'admin_roles.save') }),
        ).toBeNull();
    });

    it('13. the CE role shows the health permissions greyed out', async () => {
        await open(<RoleShow {...roleShow('CE')} />, '/admin/roles/r-ce');

        expect(
            screen.getAllByText(w('en', 'admin_roles.matrix.never_health'))
                .length,
        ).toBeGreaterThan(0);
        for (const key of [
            'vault.records.read',
            'prescriptions.prescriptions.read',
            'admin.reports.run',
        ]) {
            expect(checkbox(key)).toBeDisabled();
        }
        expect(checkbox('admin.web_pages.edit')).toBeEnabled();
    });

    it('14. CE writes a post with a link and a picture and schedules it', async () => {
        fetchAnswers(() => ({
            fileId: 'f9',
            url: '/brand/dorodi-mark-full-colour.svg',
            deleteUrl: '/admin/cms/images/f9',
        }));
        const empty = cmsEdit({
            draft: {
                versionNo: 0,
                title: '',
                summary: '',
                blocks: [],
                seo: { title: null, description: null },
            },
            versions: [],
            entry: {
                ...cmsEdit().entry,
                scheduledVersionNo: null,
                scheduledFor: null,
            },
        });
        server(undefined, { draft: empty.draft });
        const view = await open(
            <CmsEdit {...empty} />,
            '/admin/cms/entries/p3',
            'CE',
        );

        await userEvent.type(
            screen.getByRole('textbox', {
                name: new RegExp(`^${w('en', 'admin_cms.edit.title')}`),
            }),
            'Dengue: signs to go to hospital',
        );
        await userEvent.selectOptions(
            screen.getByRole('combobox', {
                name: w('en', 'admin_cms.block.to_add'),
            }),
            'paragraph',
        );
        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'admin_cms.block.add'),
            }),
        );
        await userEvent.type(
            screen.getByRole('textbox', {
                name: like('en', 'admin_cms.block.text'),
            }),
            'Read the DGHS advice',
        );
        await userEvent.type(
            screen.getByRole('textbox', {
                name: like('en', 'admin_cms.block.link'),
            }),
            'https://dghs.gov.bd',
        );
        await userEvent.upload(
            screen.getByLabelText(w('en', 'admin_cms.block.type.image')),
            new File(['x'], 'net.png', { type: 'image/png' }),
        );
        await userEvent.type(
            await screen.findByRole('textbox', {
                name: like('en', 'admin_cms.block.alt'),
            }),
            'A mosquito net over a bed',
        );
        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'admin_cms.save_draft'),
            }),
        );

        await expect
            .poll(calls)
            .toEqual(['POST /admin/cms/entries/p3/versions']);
        const blocks = sent[0]?.data.blocks as { type: string }[];
        expect(blocks).toEqual([
            expect.objectContaining({
                type: 'paragraph',
                spans: [
                    expect.objectContaining({
                        text: 'Read the DGHS advice',
                        href: 'https://dghs.gov.bd',
                    }),
                ],
            }),
            expect.objectContaining({
                type: 'image',
                fileId: 'f9',
                alt: 'A mosquito net over a bed',
            }),
        ]);

        // The saved version comes back; publish it at 22/12/2026 08:00 Dhaka. It is not on
        // /api/v1/cms/posts before that minute and is after (CmsScheduleTest).
        sent = [];
        await next(
            view,
            <CmsEdit
                {...cmsEdit({
                    entry: {
                        ...cmsEdit().entry,
                        scheduledVersionNo: null,
                        scheduledFor: null,
                    },
                })}
            />,
            '/admin/cms/entries/p3',
            'CE',
        );
        await userEvent.fill(
            screen.getByLabelText(w('en', 'admin_cms.publish.on')),
            '2026-12-22T08:00',
        );
        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'admin_cms.publish.at_time'),
            }),
        );
        await expect
            .poll(calls)
            .toEqual(['POST /admin/cms/entries/p3/publish']);
        expect(sent[0]?.data).toEqual({
            versionId: 'v2',
            scheduledFor: '2026-12-22 08:00',
        });
    });

    it('15. CE publishes new terms and the page shows "Legal draft" again', async () => {
        server();
        const cleared: CmsEditPageProps = {
            ...cmsLegalEdit(),
            entry: { ...cmsLegalEdit().entry, isLegalDraft: false },
        };
        const view = await open(
            <CmsEdit {...cleared} />,
            '/admin/cms/entries/e8',
            'CE',
        );
        expect(
            screen.getByText(w('en', 'admin_cms.legal.is_final')),
        ).toBeVisible();

        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'admin_cms.publish.now'),
            }),
        );
        await expect
            .poll(calls)
            .toEqual(['POST /admin/cms/entries/e8/publish']);
        expect(sent[0]?.data).toEqual({ versionId: 'v3' });

        // CmsLegalDraftTest: the publish sets the flag again; the page and the list say so.
        const edited = await next(
            view,
            <CmsEdit {...cmsLegalEdit()} />,
            '/admin/cms/entries/e8',
            'CE',
        );
        expect(
            screen.getByText(w('en', 'admin_cms.legal.is_draft')),
        ).toBeVisible();
        expect(
            screen.getAllByText(w('en', 'admin_cms.legal_draft')).length,
        ).toBeGreaterThan(1);
        await next(
            edited,
            <CmsIndex {...cmsIndex('pages')} />,
            '/admin/cms/pages',
            'CE',
        );
        const terms = screen.getByText('Terms of use').closest('tr')!;
        expect(
            within(terms).getAllByText(w('en', 'admin_cms.legal_draft')).length,
        ).toBeGreaterThan(0);
    });

    it('16. CE gives two FAQ entries an order number and both language rows show it', async () => {
        server();
        const faq = (
            id: string,
            slug: string,
            locale: 'bn' | 'en',
            sort: number,
            title: string,
        ) =>
            cmsEdit({
                entry: {
                    ...cmsEdit().entry,
                    id,
                    kind: 'faq',
                    slug,
                    locale,
                    sort,
                    version: `W/"${id}-1"`,
                    scheduledVersionNo: null,
                    scheduledFor: null,
                },
                draft: { ...cmsEdit().draft, title },
                actions: {
                    ...cmsEdit().actions,
                    order: `/admin/cms/entries/${id}/order`,
                    back: '/admin/cms/pages',
                },
            });
        const setOrder = async (sort: string) => {
            const box = screen.getByRole('textbox', {
                name: like('en', 'admin_cms.order.label'),
            });
            await userEvent.clear(box);
            await userEvent.type(box, sort);
            await clickByHand(
                screen.getByRole('button', {
                    name: w('en', 'admin_cms.order.save'),
                }),
            );
        };

        const view = await open(
            <CmsEdit
                {...faq('e10', 'booking', 'en', 1, 'Booking questions')}
            />,
            '/admin/cms/entries/e10',
            'CE',
        );
        await setOrder('3');
        const second = await next(
            view,
            <CmsEdit
                {...faq('e11', 'payments', 'en', 2, 'Payment questions')}
            />,
            '/admin/cms/entries/e11',
            'CE',
        );
        await setOrder('4');
        await expect
            .poll(calls)
            .toEqual([
                'PATCH /admin/cms/entries/e10/order',
                'PATCH /admin/cms/entries/e11/order',
            ]);
        expect(sent[0]?.data).toEqual({ sort: 3, version: 'W/"e10-1"' });
        expect(sent[1]?.data).toEqual({ sort: 4, version: 'W/"e11-1"' });

        // CmsEntryOrderTest: the number is written on both language rows. The Bangla row of the
        // first entry shows 3, and the list shows 3 and 4.
        const bangla = await next(
            second,
            <CmsEdit {...faq('e9', 'booking', 'bn', 3, 'বুকিং নিয়ে প্রশ্ন')} />,
            '/admin/cms/entries/e9',
            'CE',
        );
        expect(
            screen.getByRole('textbox', {
                name: like('en', 'admin_cms.order.label'),
            }),
        ).toHaveValue('3');
        const listed = cmsIndex('pages');
        await next(
            bangla,
            <CmsIndex
                {...cmsIndex('pages', {
                    entries: pageOf(
                        listed.entries.data.map((row) =>
                            row.slug === 'booking'
                                ? { ...row, sort: 3 }
                                : row.slug === 'payments'
                                  ? { ...row, sort: 4 }
                                  : row,
                        ),
                    ),
                })}
            />,
            '/admin/cms/pages',
            'CE',
        );
        expect(
            within(
                screen.getByText('Booking questions').closest('tr')!,
            ).getByText('3'),
        ).toBeVisible();
        expect(
            within(
                screen.getByText('Payment questions').closest('tr')!,
            ).getByText('4'),
        ).toBeVisible();
    });

    it('17. OPS turns a district off and its upazilas show off', async () => {
        server();
        const view = await open(
            <AreasIndex {...districtsProps()} />,
            '/admin/areas/v1/children',
            'OPS',
        );

        const barguna = screen.getByRole('switch', { name: 'Barguna' });
        expect(barguna).toBeChecked();
        await clickByHand(barguna);
        expect(
            screen.getByText(w('en', 'admin_areas.not_saved')),
        ).toBeVisible();
        await clickByHand(
            screen.getByRole('button', {
                name: w('en', 'admin_areas.save_coverage'),
            }),
        );
        await confirmWithReason(
            w('en', 'admin_areas.save_coverage'),
            'The Barguna partner closed.',
        );

        const coverage = districtsProps().actions.coverage;
        await expect.poll(calls).toEqual([`PUT ${coverage}`]);
        expect(sent[0]?.data).toMatchObject({
            changes: [
                expect.objectContaining({ area_id: 'd1', in_coverage: false }),
            ],
            reason: 'The Barguna partner closed.',
        });

        // AreasCoverageTest: every upazila below goes off; the district's children say so.
        const upazilas = areasProps();
        await next(
            view,
            <AreasIndex
                {...areasProps({
                    nodes: upazilas.nodes.map((node) => ({
                        ...node,
                        inCoverage: false,
                    })),
                })}
            />,
            '/admin/areas/d1/children',
            'OPS',
        );
        const switches = screen.getAllByRole('switch');
        expect(switches).toHaveLength(upazilas.nodes.length);
        for (const one of switches) {
            expect(one).not.toBeChecked();
        }
    });
});
