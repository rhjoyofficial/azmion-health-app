// AD-07 against a lost update (review RW8E2, M10): the ticks and the version they stand on are ONE
// snapshot. A right another admin gave while this page was kept (a step-up answer, another write)
// is never taken away by old ticks under the new version: Save waits for the fresh values.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    STEP_UP,
    askStepUp,
    confirmWithReason,
    lastWrite,
    passStepUp,
} from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { both, roleShow } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import type { RoleShowPageProps } from '@/types/admin-pages';
import RoleShow from './show';

type User = ReturnType<typeof userEvent.setup>;

const CHANGED = 'This was changed by someone else after you opened the form.';
const GIVEN = 'admin.brand.set';
const EDITED = 'settings.edit';

const first = roleShow('OPS', {
    permissions: [EDITED, GIVEN, 'admin.areas.manage'].map((key, at) => ({
        key,
        label: both(`permissions.${key}`),
        module: 'M11',
        granted: at === 2,
        touchesHealthData: false,
        protected: false,
        outsideCeiling: false,
        letter: 'A',
    })),
});

/** The page after another admin gave this role one more right. */
const second: RoleShowPageProps = {
    ...first,
    version: 'W/"OPS-2"',
    permissions: first.permissions.map((row) =>
        row.key === GIVEN ? { ...row, granted: true } : row,
    ),
};

const tick = (key: string) =>
    screen.getByRole('checkbox', { name: both(`permissions.${key}`).en });
const save = () => screen.getByRole('button', { name: 'Save changes' });

async function saveChanges(user: User) {
    await user.click(save());
    await confirmWithReason(user, 'Save change');
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/roles/ops', {
        permissions: ['foundation.roles.manage'],
        stepUp: STEP_UP,
    });
});

describe('role permissions, a newer version under a kept page', () => {
    it('own ticks are kept, and nothing is saved until the fresh values are loaded', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<RoleShow {...first} />);

        await user.click(tick(EDITED));
        rerender(<RoleShow {...second} />);

        expect(screen.getByText(CHANGED)).toBeInTheDocument();
        expect(tick(EDITED)).toBeChecked();
        expect(save()).toBeDisabled();

        await user.click(
            screen.getByRole('button', { name: 'Load the fresh values' }),
        );
        expect(tick(GIVEN)).toBeChecked();
        await user.click(tick(EDITED));
        await saveChanges(user);

        expect(lastWrite('visit').data).toMatchObject({
            add: [EDITED],
            remove: [],
            version: 'W/"OPS-2"',
        });
    });

    it('an untouched page goes on from the fresh rights', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<RoleShow {...first} />);

        rerender(<RoleShow {...second} />);
        expect(screen.queryByText(CHANGED)).toBeNull();
        expect(tick(GIVEN)).toBeChecked();
        expect(save()).toBeDisabled();
        await user.click(tick(EDITED));
        await saveChanges(user);

        expect(lastWrite('visit').data).toMatchObject({
            add: [EDITED],
            remove: [],
            version: 'W/"OPS-2"',
        });
    });

    it('the write repeated after the step-up is the one that was confirmed', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<RoleShow {...first} />);

        await user.click(tick(EDITED));
        await saveChanges(user);
        askStepUp('visit');
        rerender(<RoleShow {...second} />);
        await passStepUp(user);

        expect(lastWrite('visit').data).toMatchObject({
            add: [EDITED],
            remove: [],
            version: first.version,
        });
    });
});
