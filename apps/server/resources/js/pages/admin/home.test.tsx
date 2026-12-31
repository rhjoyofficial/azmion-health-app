// AD-03 admin home (plan-WP-07 decision 34): the active role picker posts the role; one role shows
// no picker; no role says to ask an admin. The SAMPLE DATA ribbon follows the shared prop.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { AdminHomePageProps } from '@/types/auth-pages';
import AdminHome from './home';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: AdminHomePageProps = {
    roles: [
        { code: 'ADM', name: 'Admin' },
        { code: 'OPS', name: 'Operations' },
        { code: 'FIN', name: 'Finance' },
    ],
    activeRole: 'ADM',
    actions: { setActiveRole: '/admin/active-role' },
    lateEmergencies: null,
    work: null,
};

function shared(sampleMode = false) {
    setPageProps(
        {
            auth: { user: { id: 'u1', name: '*******678' }, permissions: [] },
            sidebar: 'expanded',
            sampleMode,
        },
        '/admin',
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    shared();
});

describe.each(['en', 'bn'] as const)('admin home, %s', (locale) => {
    it('has the role picker and no axe violation', async () => {
        const { container } = renderKit(<AdminHome {...props} />, { locale });

        expect(screen.getAllByRole('radio')).toHaveLength(3);
        await expectNoAxeViolations(container);
    });
});

describe('admin home', () => {
    it('says the active role and posts a new one', async () => {
        const user = userEvent.setup();
        renderKit(<AdminHome {...props} />);

        expect(
            screen.getByText('You are working as Admin.'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Switch role' }),
        ).toBeDisabled();

        await user.click(screen.getByRole('radio', { name: 'Finance' }));
        await user.click(screen.getByRole('button', { name: 'Switch role' }));

        expect(post).toHaveBeenCalledWith(
            '/admin/active-role',
            { role: 'FIN' },
            expect.any(Object),
        );
    });

    it('one role: no picker', () => {
        renderKit(
            <AdminHome
                {...props}
                roles={[{ code: 'OPS', name: 'Operations' }]}
                activeRole="OPS"
            />,
        );

        expect(screen.queryByRole('radio')).toBeNull();
        expect(
            screen.getByText('You are working as Operations.'),
        ).toBeInTheDocument();
    });

    it('no role: says to ask an admin', () => {
        renderKit(<AdminHome {...props} roles={[]} activeRole={null} />);

        expect(screen.getByText('No role yet')).toBeInTheDocument();
    });

    it('sample mode shows the SAMPLE DATA ribbon', () => {
        shared(true);
        renderKit(<AdminHome {...props} />);

        expect(
            screen.getByRole('region', { name: 'Sample data' }),
        ).toBeInTheDocument();
    });
});
