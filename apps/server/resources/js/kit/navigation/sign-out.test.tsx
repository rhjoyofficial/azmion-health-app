// Screenshot round 2 (Figma Sidebar 163:3225): the sidebar footer has a sign-out icon button right
// of the user block when expanded; the rail shows only the person. It posts to /sign-out (plan-WP-07:
// the Fortify logout route is gone) unless the page passes its own action (the gallery does nothing).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { House } from 'lucide-react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { SidebarProvider } from '@/components/ui/sidebar';
import { AdminLayout } from '@/kit/layouts/work-area-layouts';
import type { NavNode } from '@/kit/navigation/nav-tree';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { SidebarUser } from './sidebar';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const nav: NavNode[] = [
    { key: 'home', labelKey: 'admin_nav.home', icon: House, href: '/admin' },
];

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps(
        {
            auth: { user: { id: 'u1' }, permissions: [] },
            sampleMode: false,
            sidebar: 'expanded',
        },
        '/admin',
    );
});

function footer(open: boolean, props: { onSignOut?: () => void } = {}) {
    return (
        <SidebarProvider defaultOpen={open}>
            <SidebarUser name="Rafiq Hasan" roleName="Admin" {...props} />
        </SidebarProvider>
    );
}

describe('sidebar sign out', () => {
    it.each([
        ['en', 'Sign out'],
        ['bn', 'সাইন আউট'],
    ] as const)(
        'is an icon button named in %s, posting to /sign-out',
        async (locale, name) => {
            const user = userEvent.setup();
            renderKit(footer(true), { locale });

            await user.click(screen.getByRole('button', { name }));
            expect(post).toHaveBeenCalledTimes(1);
            expect(post).toHaveBeenCalledWith('/sign-out');
        },
    );

    it('runs the page action instead when one is given (the gallery)', async () => {
        const user = userEvent.setup();
        const onSignOut = vi.fn();
        renderKit(footer(true, { onSignOut }));

        await user.click(screen.getByRole('button', { name: 'Sign out' }));
        expect(onSignOut).toHaveBeenCalledTimes(1);
        expect(post).not.toHaveBeenCalled();
    });

    it('is not on the rail, which shows only the person', () => {
        renderKit(footer(false));

        expect(
            screen.queryByRole('button', { name: 'Sign out' }),
        ).not.toBeInTheDocument();
        expect(screen.getByText('Rafiq Hasan')).toHaveClass('sr-only');
    });

    it('is in the admin layout sidebar footer with no extra prop', () => {
        renderKit(
            <AdminLayout
                title="Dashboard"
                nav={nav}
                user={{ name: 'Rafiq Hasan', role: 'Admin' }}
            >
                <p>page</p>
            </AdminLayout>,
        );

        const sidebar = document.querySelector('[data-slot="sidebar"]');
        expect(sidebar).not.toBeNull();
        expect(
            within(sidebar as HTMLElement).getByRole('button', {
                name: 'Sign out',
            }),
        ).toBeInTheDocument();
    });
});
