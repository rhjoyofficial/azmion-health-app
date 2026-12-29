// AD-08 staff detail (plan-WP-09 decisions 35 to 38, 54): name and title, the BMDC number, the
// phone change (typed twice, shown in full), Give role / Remove role with the roles version,
// lock, unlock, reset second step (a second admin approves when the target holds ADM), and one's
// own account without the role, BMDC and phone forms. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { StaffShowPageProps } from '@/types/admin-pages';
import StaffShow from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const props: StaffShowPageProps = {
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
            code: 'ADM',
            nameBn: 'অ্যাডমিন',
            nameEn: 'Admin',
            needsEnrolment: true,
        },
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

async function giveReason(text: string) {
    const dialog = screen.getByRole('alertdialog');
    await userEvent.type(
        within(dialog).getByRole('textbox', { name: /^Reason for the change/ }),
        text,
    );

    return dialog;
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff/u1', {
        permissions: ['foundation.roles.manage'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'staff detail, %s',
    (_name, look) => {
        it('has the name, the glossary words and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<StaffShow {...props} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', { level: 1, name: 'Nadia Rahman' }),
            ).toBeInTheDocument();
            for (const word of en
                ? [
                      'Give role',
                      'Remove role',
                      'Lock account',
                      'Reset second step',
                      'Change phone number',
                  ]
                : [
                      'দায়িত্ব দিন',
                      'দায়িত্ব সরান',
                      'অ্যাকাউন্ট লক করুন',
                      'দ্বিতীয় ধাপ রিসেট করুন',
                      'ফোন নম্বর পরিবর্তন করুন',
                  ]) {
                expect(screen.getAllByText(word).length).toBeGreaterThan(0);
            }
            expect(
                screen.getByRole('link', {
                    name: en ? 'History' : 'ইতিহাস',
                }),
            ).toHaveAttribute('href', '/admin/staff/u1/history');
            await expectNoAxeViolations(container);
        });
    },
);

describe('staff detail', () => {
    it('gives a role with the roles version and a reason', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Give role: Finance staff' }),
        );
        const dialog = await giveReason('Covers finance');
        await user.click(
            within(dialog).getByRole('button', { name: 'Give role' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/staff/u1/roles',
            expect.objectContaining({
                method: 'put',
                data: {
                    roles: ['OPS', 'FIN'],
                    rolesVersion: 'W/"s1"',
                    reason: 'Covers finance',
                },
            }),
        );
    });

    it('removes a role', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...props} />);

        await user.click(
            screen.getByRole('button', {
                name: 'Remove role: Operations staff',
            }),
        );
        const dialog = await giveReason('Moved team');
        await user.click(
            within(dialog).getByRole('button', { name: 'Remove role' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/staff/u1/roles',
            expect.objectContaining({
                method: 'put',
                data: {
                    roles: [],
                    rolesVersion: 'W/"s1"',
                    reason: 'Moved team',
                },
            }),
        );
    });

    it('offers the admin role only once the second step is set', () => {
        renderKit(
            <StaffShow
                {...props}
                secondStep={{ method: null, enrolled: false, enrolUntil: null }}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'Give role: Admin' }),
        ).toBeDisabled();
        expect(
            screen.getByText('Only after the second step is set.'),
        ).toBeInTheDocument();
    });

    it('saves the name and title with the profile version', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...props} />);
        const name = screen.getByRole('textbox', { name: 'Name' });

        await user.clear(name);
        await user.type(name, 'Nadia R. Rahman');
        await user.click(
            screen.getByRole('button', { name: 'Save name and title' }),
        );
        const dialog = await giveReason('Spelling');
        await user.click(
            within(dialog).getByRole('button', { name: 'Save change' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/staff/u1',
            expect.objectContaining({
                method: 'patch',
                data: {
                    displayName: 'Nadia R. Rahman',
                    title: 'Operations lead',
                    version: 'W/"p1"',
                    reason: 'Spelling',
                },
            }),
        );
    });

    it('keeps the window with the reason when the page was open too long', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...props} />);
        await user.type(
            screen.getByRole('textbox', { name: 'BMDC number' }),
            'SAMPLE-ML-0001',
        );
        await user.click(
            screen.getByRole('button', { name: 'Save BMDC number' }),
        );
        const bmdc = await giveReason('Named medical lead');
        await user.click(
            within(bmdc).getByRole('button', { name: 'Save change' }),
        );
        const sentBmdc = visit.mock.lastCall![1]!;
        act(() => {
            sentBmdc.onError?.({ expired: '' });
            sentBmdc.onFinish?.({} as never);
        });
        expect(screen.getByDisplayValue('Named medical lead')).toBeVisible();
        await user.click(within(bmdc).getByRole('button', { name: 'Cancel' }));

        // This one is sent without the shared run.
        await user.type(
            screen.getByRole('textbox', { name: /^Name/ }),
            ' Khan',
        );
        await user.click(
            screen.getByRole('button', { name: 'Save name and title' }),
        );
        const name = await giveReason('Married');
        await user.click(
            within(name).getByRole('button', { name: 'Save change' }),
        );
        const sentName = visit.mock.lastCall![1]!;
        act(() => {
            sentName.onError?.({ expired: '' });
            sentName.onFinish?.({} as never);
        });
        expect(screen.getByDisplayValue('Married')).toBeVisible();
    });

    it('saves the BMDC number', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...props} />);

        await user.type(
            screen.getByRole('textbox', { name: 'BMDC number' }),
            'SAMPLE-ML-0001',
        );
        await user.click(
            screen.getByRole('button', { name: 'Save BMDC number' }),
        );
        const dialog = await giveReason('Named medical lead');
        await user.click(
            within(dialog).getByRole('button', { name: 'Save change' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/staff/u1/bmdc',
            expect.objectContaining({
                method: 'put',
                data: {
                    bmdcNumber: 'SAMPLE-ML-0001',
                    version: 'W/"p1"',
                    reason: 'Named medical lead',
                },
            }),
        );
    });

    it('changes the phone number, shown in full first', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Change phone number' }),
        );
        const sheet = screen.getByRole('dialog', {
            name: 'Change phone number',
        });
        await user.type(
            within(sheet).getByRole('textbox', { name: 'New phone number' }),
            '01812345678',
        );
        await user.type(
            within(sheet).getByRole('textbox', {
                name: 'New phone number again',
            }),
            '01812345678',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Continue' }),
        );
        const dialog = screen.getByRole('alertdialog', {
            name: 'Change the number to +8801812345678?',
        });
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Lost SIM',
        );
        await user.click(
            within(dialog).getByRole('button', {
                name: 'Change phone number',
            }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/staff/u1/phone',
            {
                phone: '+8801812345678',
                phoneAgain: '+8801812345678',
                reason: 'Lost SIM',
            },
            expect.any(Object),
        );
    });

    it('asks a second admin for the reset when the target holds ADM, with no approver id (FIX-1)', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...props} needsApprover />);

        await user.click(
            screen.getByRole('button', { name: 'Reset second step' }),
        );
        const dialog = screen.getByRole('alertdialog');
        expect(within(dialog).queryByRole('combobox')).toBeNull();
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Lost phone',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Reset second step' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/staff/u1/reset-second-step',
            { reason: 'Lost phone' },
            expect.any(Object),
        );
    });

    it('locks the account with a reason', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...props} />);

        await user.click(screen.getByRole('button', { name: 'Lock account' }));
        const dialog = await giveReason('On leave');
        await user.click(
            within(dialog).getByRole('button', { name: 'Lock account' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/staff/u1/lock',
            { reason: 'On leave' },
            expect.any(Object),
        );
    });

    it('own account: no role, BMDC or phone change', () => {
        renderKit(
            <StaffShow
                {...props}
                isSelf
                actions={{
                    ...props.actions,
                    setBmdc: null,
                    changePhone: null,
                    setRoles: null,
                }}
            />,
        );

        expect(
            screen.getByText(
                'This is your own account. Another admin changes your roles, BMDC number and phone number.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Change phone number' }),
        ).toBeNull();
        expect(screen.queryByText('Remove role')).toBeNull();
        expect(
            screen.queryByRole('textbox', { name: 'BMDC number' }),
        ).toBeNull();
    });
});
