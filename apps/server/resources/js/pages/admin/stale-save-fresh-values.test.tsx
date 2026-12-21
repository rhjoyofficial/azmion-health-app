// A stale save (kit README, "A stale save on a form"): the server answers 409 with X-Inertia-Redirect
// and the Inertia client visits the page again with THE SAME visit options (Inertia 3.11 core,
// Response.handleNonInertiaResponse). A plain `preserveState: true` then keeps what the old page
// held (ticks, typed names) over the fresh values, against the README ("What the person typed is
// not saved and is not kept: the form shows the fresh values"). Every write that carries a version
// must keep its state only when the page that came back is not the stale one. Proven in a real
// browser for the role page (pages/admin-stale-save.browser.test.tsx); here for the shared write
// path and the two pages that call Inertia themselves with a version (staff name, area names).
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { sendAction } from '@/kit/auth/step-up-dialog';
import { setAdminPage } from '@/kit/test/admin';
import { areasProps, staffShow } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import AreasIndex from './areas/index';
import StaffShow from './staff/show';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

/** What Inertia does with the option on the page that came back (RequestParams.resolvePreserveOption). */
function keeps(
    options: VisitOptions | undefined,
    errors: Record<string, string>,
) {
    const value = options?.preserveState;
    const page = { props: { errors } } as never;

    if (typeof value === 'function') {
        return value(page);
    }

    if (value === 'errors') {
        return Object.keys(errors).length > 0;
    }

    // Router.visit's own default: a write keeps the state (preserveState ?? method !== 'get').
    return value ?? (options?.method ?? 'get') !== 'get';
}

function expectFreshOnStale(options: VisitOptions | undefined) {
    // Back from a stale save: start again from the fresh props.
    expect(
        keeps(options, {
            stale_write: 'Someone else changed this. Reload and try again.',
        }),
    ).toBe(false);
    // A field refused (422 back to the page): keep what was typed, to fix it.
    expect(keeps(options, { displayName: 'Too long.' })).toBe(true);
    // Saved: the page stays as it is (no jump, no lost scroll).
    expect(keeps(options, {})).toBe(true);
}

beforeEach(() => {
    vi.clearAllMocks();
});

describe('after a stale save the page shows the fresh values', () => {
    it('the shared write path (useAdminRun, sendAction): PUT and DELETE', () => {
        sendAction({ method: 'put', url: '/admin/roles/r1/permissions' });
        sendAction({ method: 'delete', url: '/admin/roles/r1' });

        expect(visit).toHaveBeenCalledTimes(2);
        expectFreshOnStale(visit.mock.calls[0]?.[1]);
        expectFreshOnStale(visit.mock.calls[1]?.[1]);
    });

    it('the staff name and title (AD-08 detail, profile version)', async () => {
        setAdminPage('/admin/staff/u001', {
            permissions: ['foundation.roles.manage'],
        });
        const user = userEvent.setup();
        renderKit(<StaffShow {...staffShow()} />);
        const name = screen.getByRole('textbox', { name: 'Name' });

        await user.clear(name);
        await user.type(name, 'Nadia R. Rahman');
        await user.click(
            screen.getByRole('button', { name: 'Save name and title' }),
        );
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Spelling',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Save change' }),
        );

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            method: 'patch',
            data: { version: 'W/"p1"' },
        });
        expectFreshOnStale(visit.mock.calls[0]?.[1]);
    });

    it('the area names and order (AD-34, row version)', async () => {
        setAdminPage('/admin/areas', { permissions: ['admin.areas.manage'] });
        const user = userEvent.setup();
        renderKit(<AreasIndex {...areasProps()} />);

        await user.click(
            screen.getByRole('button', { name: 'Edit Barguna Sadar' }),
        );
        const name = screen.getByLabelText(/^Name in English/);
        await user.clear(name);
        await user.type(name, 'Barguna Town');
        await user.type(
            screen.getByLabelText(/^Reason for the change/),
            'Spelling',
        );
        await user.click(screen.getByRole('button', { name: 'Save area' }));

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'patch' });
        expectFreshOnStale(visit.mock.calls[0]?.[1]);
    });
});
