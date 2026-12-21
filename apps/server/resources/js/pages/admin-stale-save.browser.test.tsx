// plan-WP-09 Proof "Screens", the last journey: two admins open one role, the first saves, and the
// second save comes back on the same page with the fresh values and the words "Someone else changed
// this. Reload and try again." The base never ran a stale save in a real browser (kit README, "A
// stale save on a form"); this file does, with the REAL Inertia client (router, page swap, flash),
// in Chromium. Only the server is played by a fake HTTP client, answering what the server answers
// (App\Core\Http\StaleWrite: 409 with X-Inertia-Redirect, then the page with errors.stale_write
// and one error toast). The server side itself is proven by Pest: RolePermissionsTest "stale case
// 1", StaleWriteTest "sends an Inertia form back to its page with 409", Wp09RaceTest "Access: two
// saves of one role from the same page".
import { createInertiaApp } from '@inertiajs/react';
import { render, screen, within } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { adminShared, roleShow } from '@/kit/test/admin-fixtures';
import { like, w } from '@/kit/test/lang-words';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import RoleShow from '@/pages/admin/roles/show';
import type { RoleShowPageProps } from '@/types/admin-pages';

// The real Inertia client in this file (browser-setup.ts mocks it for every other page test).
vi.unmock('@inertiajs/react');

type Sent = { method: string; url: string; data: unknown };
type Answer = { status: number; data: string; headers: Record<string, string> };

const startUrl = window.location.href;

afterEach(() => {
    // Inertia moved the address to the role page; the next test starts where the runner left it.
    window.history.replaceState(null, '', startUrl);
});

/** The shared props of a signed-in admin, as the server sends them on every page (SharedUiProps). */
function shared(errors: Record<string, string> = {}): Record<string, unknown> {
    return {
        sidebar: 'expanded',
        brand: {
            name_en: 'Dorodi',
            name_bn: 'দরদী',
            name: 'Dorodi',
            logo_url: '/brand/dorodi-mark-full-colour.svg',
            css_vars: {},
            version: 'design',
        },
        prefs: {
            locale: 'en',
            locales: ['bn', 'en'],
            digits: 'latin',
            number_grouping: 'lakh',
            large_text: false,
            low_data: false,
            theme: 'light',
        },
        ...adminShared('ADM', { errors }),
    };
}

function rolePage(
    props: RoleShowPageProps,
    errors: Record<string, string> = {},
    flash: Record<string, unknown> = {},
) {
    return {
        component: 'admin/roles/show',
        props: { ...shared(errors), ...props },
        url: '/admin/roles/r-ops',
        version: null,
        clearHistory: false,
        encryptHistory: false,
        flash,
    };
}

it('a stale role save comes back on the same page with the fresh ticks, the words, and the fresh version for the next save', async () => {
    await browser.viewport(1440, 900);
    await preloadMessages('en');
    const stale = w('en', 'common.errors.stale_write');
    const opened = roleShow('OPS');
    // Meanwhile the first admin gave OPS "settings.edit": the role is now at version 2.
    const fresh = roleShow('OPS', {
        version: 'W/"OPS-2"',
        permissions: opened.permissions.map((row) =>
            row.key === 'settings.edit' ? { ...row, granted: true } : row,
        ),
    });
    const sent: Sent[] = [];
    let saves = 0;
    const answer = async (config: {
        method: string;
        url: string;
        data?: unknown;
    }): Promise<Answer> => {
        const path = new URL(config.url, window.location.origin).pathname;
        sent.push({
            method: config.method.toUpperCase(),
            url: path,
            data: config.data,
        });

        if (path === '/admin/roles/r-ops/permissions') {
            saves += 1;

            // The first save is stale (StaleWrite::response): 409, back to the page of the form.
            return saves === 1
                ? {
                      status: 409,
                      data: JSON.stringify({
                          code: 'stale_write',
                          title: stale,
                      }),
                      headers: {
                          'content-type': 'application/problem+json',
                          'x-inertia-redirect': `${window.location.origin}/admin/roles/r-ops`,
                      },
                  }
                : {
                      status: 200,
                      data: JSON.stringify(rolePage(fresh)),
                      headers: { 'x-inertia': 'true' },
                  };
        }

        // The visit the redirect asks for: the fresh page, the words, and one error toast.
        return {
            status: 200,
            data: JSON.stringify(
                rolePage(
                    fresh,
                    { stale_write: stale },
                    { toast: { type: 'error', message: stale } },
                ),
            ),
            headers: { 'x-inertia': 'true' },
        };
    };

    const mount = document.createElement('div');
    mount.id = 'app';
    document.body.append(mount);
    await createInertiaApp({
        // The page object the server would print; Inertia fills the rest (scroll, remembered state).
        page: rolePage(opened) as never,
        resolve: () => RoleShow,
        layout: () => KitRoot,
        progress: false,
        http: { request: answer } as never,
        setup: ({ App, props }) => {
            render(
                <TooltipProvider delayDuration={0}>
                    <App {...props} />
                </TooltipProvider>,
                { container: mount },
            );
        },
    });

    const tick = (key: string) =>
        screen.findByRole('checkbox', {
            name: like('en', `permissions.${key}`),
        });

    // The second admin, on the page opened before the first one saved, ticks "bank details".
    expect(await tick('settings.edit')).not.toBeChecked();
    await userEvent.click(await tick('doctors.bank_details.read'));
    await userEvent.click(
        screen.getByRole('button', { name: w('en', 'admin_roles.save') }),
    );
    const confirm = await screen.findByRole('alertdialog');
    await userEvent.type(
        within(confirm).getByLabelText(like('en', 'admin_common.reason.label')),
        'Finance asked for it.',
    );
    await userEvent.click(
        within(confirm).getByRole('button', {
            name: w('en', 'admin_common.save_change'),
        }),
    );

    // The words show (the error toast of the flash) ...
    expect(await screen.findByText(stale)).toBeVisible();
    await expect
        .poll(() => sent.map(({ method, url }) => `${method} ${url}`))
        .toEqual([
            'PUT /admin/roles/r-ops/permissions',
            'GET /admin/roles/r-ops',
        ]);
    expect(sent[0]?.data).toMatchObject({
        add: ['doctors.bank_details.read'],
        remove: [],
        version: 'W/"OPS-1"',
    });
    // ... and the page shows the fresh ticks: the first admin's key on, nothing of what this admin
    // ticked kept (kit README: "What the person typed is not saved and is not kept").
    await expect
        .poll(async () =>
            (await tick('settings.edit')).getAttribute('aria-checked'),
        )
        .toBe('true');
    expect(await tick('doctors.bank_details.read')).not.toBeChecked();
    expect(
        screen.getByRole('button', { name: w('en', 'admin_roles.save') }),
    ).toBeDisabled();

    // Saving again sends the fresh version, never the old one.
    await userEvent.click(await tick('doctors.bank_details.read'));
    await userEvent.click(
        screen.getByRole('button', { name: w('en', 'admin_roles.save') }),
    );
    const again = await screen.findByRole('alertdialog');
    await userEvent.type(
        within(again).getByLabelText(like('en', 'admin_common.reason.label')),
        'Finance asked for it.',
    );
    await userEvent.click(
        within(again).getByRole('button', {
            name: w('en', 'admin_common.save_change'),
        }),
    );
    await expect.poll(() => sent.length).toBe(3);
    expect(sent[2]?.data).toMatchObject({
        add: ['doctors.bank_details.read'],
        remove: [],
        version: 'W/"OPS-2"',
    });
});
