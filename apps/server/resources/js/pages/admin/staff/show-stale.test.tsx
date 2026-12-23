// AD-08 staff detail against a lost update (security check of 22 Dec): the name, title and BMDC
// forms keep their values in state, and the page is kept by every write on it (a role change, a
// lock, a save). A newer profile that arrives on such a visit must never be saved over with the
// old values under its own new version: an untouched form goes on from the fresh values, and a
// form with typing keeps the version it was typed on, so the server refuses it as stale.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type { StaffShowPageProps } from '@/types/admin-pages';
import StaffShow from './show';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const first: StaffShowPageProps = {
    profile: {
        userId: 'u1',
        displayName: 'Nadia Rahman',
        title: 'Operations lead',
        bmdcNumber: null,
        phoneMasked: '*******001',
        status: 'active',
        isSample: false,
        version: 'W/"p1"',
    },
    roles: { codes: ['OPS'], rolesVersion: 'W/"s1"' },
    roleOptions: [
        {
            code: 'OPS',
            nameBn: 'অপারেশনস স্টাফ',
            nameEn: 'Operations staff',
            needsEnrolment: false,
        },
        {
            code: 'FIN',
            nameBn: 'ফাইন্যান্স স্টাফ',
            nameEn: 'Finance staff',
            needsEnrolment: false,
        },
    ],
    secondStep: { method: 'pin', enrolled: true, enrolUntil: null },
    isSelf: false,
    needsApprover: false,
    approvals: [],
    write: { stepUp: true },
    actions: {
        updateProfile: '/admin/staff/u1',
        setBmdc: '/admin/staff/u1/bmdc',
        changePhone: '/admin/staff/u1/phone',
        setRoles: '/admin/staff/u1/roles',
        lock: '/admin/staff/u1/lock',
        unlock: null,
        resetSecondStep: '/admin/staff/u1/reset-second-step',
        reopenInvite: null,
        history: '/admin/staff/u1/history',
        back: '/admin/staff',
        approvals: '/admin/staff-approvals',
    },
};

/** The page after another admin saved the profile: a newer version, another name and a BMDC number. */
const second: StaffShowPageProps = {
    ...first,
    profile: {
        ...first.profile,
        displayName: 'Nadia R. Khan',
        bmdcNumber: 'A-12345',
        version: 'W/"p2"',
    },
    roles: { codes: ['OPS', 'FIN'], rolesVersion: 'W/"s2"' },
};

/** The page after a save of another part of the same record: a newer version, the same name and title. */
const bmdcSaved: StaffShowPageProps = {
    ...first,
    profile: { ...first.profile, bmdcNumber: 'A-12345', version: 'W/"p2"' },
};

const CHANGED = 'This was changed by someone else after you opened the form.';

type Sent = { method?: string; data?: Record<string, unknown> };

function lastSent(): Record<string, unknown> {
    const options = visit.mock.calls[visit.mock.calls.length - 1][1] as Sent;

    return options.data ?? {};
}

async function confirmWith(
    user: ReturnType<typeof userEvent.setup>,
    button: string,
) {
    await user.click(screen.getByRole('button', { name: button }));
    const dialog = screen.getByRole('alertdialog');
    await user.type(
        within(dialog).getByRole('textbox', { name: /^Reason for the change/ }),
        'Correction',
    );
    await user.click(
        within(dialog).getByRole('button', { name: 'Save change' }),
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff/u1', {
        permissions: ['foundation.roles.manage'],
    });
});

describe('staff detail, a newer profile under kept forms', () => {
    it('untouched forms show the fresh values and offer nothing to save', () => {
        const { rerender } = renderKit(<StaffShow {...first} />);

        rerender(<StaffShow {...second} />);

        expect(screen.getByRole('textbox', { name: 'Name' })).toHaveValue(
            'Nadia R. Khan',
        );
        expect(
            screen.getByRole('textbox', { name: 'BMDC number' }),
        ).toHaveValue('A-12345');
        expect(
            screen.getByRole('button', { name: 'Save name and title' }),
        ).toBeDisabled();
        expect(
            screen.getByRole('button', { name: 'Save BMDC number' }),
        ).toBeDisabled();
        expect(screen.queryByText(CHANGED)).toBeNull();
    });

    it('a title typed after the visit is saved beside the fresh name, never the old one', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<StaffShow {...first} />);

        rerender(<StaffShow {...second} />);
        const title = screen.getByRole('textbox', { name: 'Job title' });
        await user.clear(title);
        await user.type(title, 'Head of operations');
        await confirmWith(user, 'Save name and title');

        expect(lastSent()).toEqual({
            displayName: 'Nadia R. Khan',
            title: 'Head of operations',
            version: 'W/"p2"',
            reason: 'Correction',
        });
    });

    it('a title typed before the visit keeps the version it was typed on', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<StaffShow {...first} />);
        const title = screen.getByRole('textbox', { name: 'Job title' });

        await user.clear(title);
        await user.type(title, 'Head of operations');
        rerender(<StaffShow {...second} />);

        expect(screen.getByText(CHANGED)).toBeInTheDocument();
        expect(screen.getByRole('textbox', { name: 'Name' })).toHaveValue(
            'Nadia Rahman',
        );

        await confirmWith(user, 'Save name and title');

        // The old pair with the OLD version: the server answers with a stale save.
        expect(lastSent()).toEqual({
            displayName: 'Nadia Rahman',
            title: 'Head of operations',
            version: 'W/"p1"',
            reason: 'Correction',
        });
    });

    it('a BMDC number typed before the visit keeps the version it was typed on', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<StaffShow {...first} />);

        await user.type(
            screen.getByRole('textbox', { name: 'BMDC number' }),
            'SAMPLE-ML-0001',
        );
        rerender(<StaffShow {...second} />);
        await confirmWith(user, 'Save BMDC number');

        expect(lastSent()).toEqual({
            bmdcNumber: 'SAMPLE-ML-0001',
            version: 'W/"p1"',
            reason: 'Correction',
        });
    });

    it('the fresh values can be loaded over the typing', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<StaffShow {...first} />);
        const title = screen.getByRole('textbox', { name: 'Job title' });

        await user.clear(title);
        await user.type(title, 'Head of operations');
        rerender(<StaffShow {...second} />);
        await user.click(
            screen.getByRole('button', { name: 'Load the fresh values' }),
        );

        expect(screen.getByRole('textbox', { name: 'Name' })).toHaveValue(
            'Nadia R. Khan',
        );
        expect(screen.getByRole('textbox', { name: 'Job title' })).toHaveValue(
            'Operations lead',
        );
        expect(screen.queryByText(CHANGED)).toBeNull();
    });

    it('a save of the BMDC number does not hold back a title typed before it', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<StaffShow {...first} />);
        const title = screen.getByRole('textbox', { name: 'Job title' });

        await user.clear(title);
        await user.type(title, 'Head of operations');
        // The record moved, the name and the title did not.
        rerender(<StaffShow {...bmdcSaved} />);

        expect(screen.queryByText(CHANGED)).toBeNull();

        await confirmWith(user, 'Save name and title');

        expect(lastSent()).toEqual({
            displayName: 'Nadia Rahman',
            title: 'Head of operations',
            version: 'W/"p2"',
            reason: 'Correction',
        });
    });
});
