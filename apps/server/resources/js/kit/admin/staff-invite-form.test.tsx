// The AD-08 invite form (plan-WP-09 decision 36): the phone typed twice (a mismatch is stopped in
// the browser), shown in full before the invite is sent; name, optional title and email; roles,
// never one that needs an enrolled second step; a reason. Both languages, Light and Night.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { StaffRoleOption } from '@/types/admin-pages';
import { StaffInviteForm } from './staff-invite-form';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const roleOptions: StaffRoleOption[] = [
    { code: 'ADM', nameBn: 'অ্যাডমিন', nameEn: 'Admin', needsEnrolment: true },
    {
        code: 'OPS',
        nameBn: 'অপারেশনস স্টাফ',
        nameEn: 'Operations staff',
        needsEnrolment: false,
    },
    {
        code: 'CE',
        nameBn: 'কনটেন্ট এডিটর',
        nameEn: 'Content editor',
        needsEnrolment: false,
    },
];

function form(locale: 'en' | 'bn' = 'en') {
    return renderKit(
        <StaffInviteForm
            open
            onOpenChange={() => undefined}
            url="/admin/staff"
            roleOptions={roleOptions}
        />,
        { locale },
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff', { permissions: ['foundation.roles.manage'] });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'invite form, %s',
    (_name, look) => {
        it('has the fields, no admin role and no axe violation', async () => {
            applyTheme(look.theme);
            form(look.locale);
            const sheet = screen.getByRole('dialog', {
                name:
                    look.locale === 'en' ? 'Invite staff' : 'স্টাফকে আমন্ত্রণ জানান',
            });

            expect(
                within(sheet).getByRole('checkbox', {
                    name:
                        look.locale === 'en'
                            ? 'Operations staff'
                            : 'অপারেশনস স্টাফ',
                }),
            ).toBeInTheDocument();
            expect(
                within(sheet).queryByRole('checkbox', {
                    name: look.locale === 'en' ? 'Admin' : 'অ্যাডমিন',
                }),
            ).toBeNull();
            await expectNoAxeViolations(sheet);
        });
    },
);

describe('invite form', () => {
    it('stops two different numbers, then shows the number in full and sends the invite', async () => {
        const user = userEvent.setup();
        form();
        const sheet = screen.getByRole('dialog', { name: 'Invite staff' });

        await user.type(
            within(sheet).getByRole('textbox', { name: 'Phone number' }),
            '01712345678',
        );
        const again = within(sheet).getByRole('textbox', {
            name: 'Phone number again',
        });
        await user.type(again, '01712345679');
        await user.type(
            within(sheet).getByRole('textbox', { name: 'Name' }),
            'Tania Akter',
        );
        await user.click(
            within(sheet).getByRole('checkbox', { name: 'Content editor' }),
        );
        await user.type(
            within(sheet).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'New content editor',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Continue' }),
        );

        expect(
            screen.getByText('The two numbers are not the same.'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).toBeNull();

        await user.clear(again);
        await user.type(again, '01712345678');
        await user.click(
            within(sheet).getByRole('button', { name: 'Continue' }),
        );
        const confirm = screen.getByRole('alertdialog', {
            name: 'Invite this person?',
        });

        expect(
            within(confirm).getByText(/\+8801712345678/),
        ).toBeInTheDocument();

        await user.click(
            within(confirm).getByRole('button', { name: 'Send invite' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/staff',
            {
                phone: '+8801712345678',
                phoneAgain: '+8801712345678',
                displayName: 'Tania Akter',
                title: '',
                email: '',
                roles: ['CE'],
                reason: 'New content editor',
            },
            expect.any(Object),
        );
    });

    it('asks for at least one role', async () => {
        const user = userEvent.setup();
        form();
        const sheet = screen.getByRole('dialog', { name: 'Invite staff' });

        await user.click(
            within(sheet).getByRole('button', { name: 'Continue' }),
        );

        expect(
            screen.getByText('Choose at least one role.'),
        ).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });
});
