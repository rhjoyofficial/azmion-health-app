// AD-08 staff detail of a partner account (WP-09 verifier round 2, R2-L1; plan-WP-09 decision 37:
// only staff roles here, partner users and their roles come in WP-22). The server closes the roles
// action and sends no role options; the page shows no Give role / Remove role button and says why
// in a short line, in both languages. A staff account keeps its roles card (pin).
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { staffShow } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import StaffShow from './show';

const partner = staffShow({
    roles: {
        codes: [],
        rolesVersion: 'W/"s0"',
        closedReason: 'partner_account',
    },
    roleOptions: [],
    actions: { ...staffShow().actions, setRoles: null },
});

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff/u001', {
        permissions: ['foundation.roles.manage'],
    });
});

describe('staff detail of a partner account', () => {
    it('says why the roles are not given here, with no role button (en)', async () => {
        const { container } = renderKit(<StaffShow {...partner} />, {
            locale: 'en',
        });

        expect(
            screen.getByText(
                'This is a partner account. Its roles come from its partner, not from this page.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /^Give role/ })).toBeNull();
        expect(
            screen.queryByRole('button', { name: /^Remove role/ }),
        ).toBeNull();
        await expectNoAxeViolations(container);
    });

    it('says it in Bangla too', () => {
        renderKit(<StaffShow {...partner} />, { locale: 'bn' });

        expect(
            screen.getByText(
                'এটি একটি পার্টনার অ্যাকাউন্ট। এর দায়িত্ব পার্টনার থেকে আসে, এই পাতা থেকে নয়।',
            ),
        ).toBeInTheDocument();
    });

    it('keeps the roles card of a staff account, without that line', () => {
        renderKit(<StaffShow {...staffShow()} />, { locale: 'en' });

        expect(
            screen.getAllByRole('button', { name: /^Give role/ }).length,
        ).toBeGreaterThan(0);
        expect(
            screen.queryByText(
                'This is a partner account. Its roles come from its partner, not from this page.',
            ),
        ).toBeNull();
    });
});
