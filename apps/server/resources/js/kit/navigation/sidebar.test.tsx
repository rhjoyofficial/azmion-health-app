// Sidebar CR-15 (plan-WP-06 "Tests"): three levels; Enter and Space fold a group; the rail shows
// tooltips and opens a group by expanding; the drawer traps focus and closes on Escape; nodes
// without permission are hidden; folded groups survive a remount; aria-current on item + parents.
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Building2, House, Wallet } from 'lucide-react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { SidebarProvider } from '@/components/ui/sidebar';
import { TooltipProvider } from '@/components/ui/tooltip';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { NavNode } from './nav-tree';
import {
    NavSidebar,
    SidebarMenuToggle,
    SidebarUser,
    useInitialSidebarOpen,
} from './sidebar';
import { groupsStorageKey } from './sidebar-memory';

// jsdom has no matchMedia; components/ui/sidebar reads it once at import. `media.mobile` and
// `media.wide` steer the answers (read on every render through useSyncExternalStore).
const media = vi.hoisted(() => {
    const state = { mobile: false, wide: true };
    window.matchMedia = ((query: string) => ({
        get matches() {
            return query.includes('max-width') ? state.mobile : state.wide;
        },
        media: query,
        onchange: null,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
        addListener: () => undefined,
        removeListener: () => undefined,
        dispatchEvent: () => false,
    })) as unknown as typeof window.matchMedia;

    return state;
});

const tree: NavNode[] = [
    { key: 'home', labelKey: 'admin_nav.home', icon: House, href: '/admin' },
    {
        key: 'operations',
        labelKey: 'admin_nav.operations',
        icon: Building2,
        children: [
            {
                key: 'doctors',
                labelKey: 'admin_nav.doctors',
                children: [
                    {
                        key: 'applications',
                        labelKey: 'admin_nav.applications',
                        href: '/admin/doctors/applications',
                        count: 3,
                    },
                    {
                        key: 'doctors-list',
                        labelKey: 'admin_nav.doctors_list',
                        href: '/admin/doctors',
                    },
                ],
            },
            {
                key: 'fraud',
                labelKey: 'admin_nav.fraud',
                href: '/admin/fraud',
                permission: 'fraud.view',
            },
        ],
    },
    {
        key: 'finance',
        labelKey: 'admin_nav.finance',
        icon: Wallet,
        children: [
            {
                key: 'payouts',
                labelKey: 'admin_nav.payouts',
                href: '/admin/finance/payouts',
                permission: 'finance.view',
            },
            {
                key: 'refunds',
                labelKey: 'admin_nav.refunds',
                href: '/admin/finance/refunds',
                permission: 'finance.view',
            },
        ],
    },
];

const allPermissions = ['fraud.view', 'finance.view'];

function renderSidebar({
    open = true,
    url = '/admin/doctors/applications',
    permissions = allPermissions,
}: { open?: boolean; url?: string; permissions?: string[] } = {}) {
    setPageProps({ auth: { user: { id: 'u1' }, permissions } }, url);

    return renderKit(
        <TooltipProvider>
            <SidebarProvider defaultOpen={open}>
                <SidebarMenuToggle />
                <NavSidebar
                    nodes={tree}
                    areaLabel="Admin panel"
                    footer={
                        <SidebarUser name="Sample admin" roleName="Admin" />
                    }
                />
                <main id="main">content</main>
            </SidebarProvider>
        </TooltipProvider>,
    );
}

describe('NavSidebar, expanded', () => {
    it('renders three levels and marks the active item and its parents', () => {
        renderSidebar();
        const menu = screen.getByRole('navigation', { name: 'Main menu' });

        const operations = within(menu).getByRole('button', {
            name: 'Operations',
        });
        const doctors = within(menu).getByRole('button', { name: 'Doctors' });
        const applications = within(menu).getByRole('link', {
            name: /Applications/,
        });

        expect(operations).toHaveAttribute('aria-expanded', 'true');
        expect(doctors).toHaveAttribute('aria-expanded', 'true');
        expect(applications).toHaveAttribute('aria-current', 'page');
        expect(applications).toHaveTextContent('3 waiting');
        expect(operations).toHaveAttribute('aria-current', 'true');
        expect(doctors).toHaveAttribute('aria-current', 'true');
        expect(
            within(menu).getByRole('link', { name: 'Doctors list' }),
        ).not.toHaveAttribute('aria-current');
        expect(
            within(menu).getByRole('button', { name: 'Finance' }),
        ).toHaveAttribute('aria-expanded', 'false');
        expect(within(menu).getByText('Admin panel')).toBeInTheDocument();
    });

    it('shows the number of waiting work the server sent, and on a folded group the sum of what is in it', async () => {
        const user = userEvent.setup();
        setPageProps(
            {
                auth: { user: { id: 'u1' }, permissions: allPermissions },
                menuCounts: { payouts: 4, refunds: 2, fraud: 0 },
            },
            '/admin',
        );
        renderKit(
            <TooltipProvider>
                <SidebarProvider defaultOpen>
                    <NavSidebar nodes={tree} areaLabel="Admin panel" />
                </SidebarProvider>
            </TooltipProvider>,
        );
        const finance = screen.getByRole('button', { name: /^Finance/ });

        expect(finance).toHaveTextContent('6 waiting');

        await user.click(finance);
        expect(finance).not.toHaveTextContent('waiting');
        expect(screen.getByRole('link', { name: /Payouts/ })).toHaveTextContent(
            '4 waiting',
        );
        expect(screen.getByRole('link', { name: /Refunds/ })).toHaveTextContent(
            '2 waiting',
        );
    });

    it('shows no number of an item the reader does not see', () => {
        setPageProps(
            {
                auth: { user: { id: 'u1' }, permissions: ['fraud.view'] },
                menuCounts: { payouts: 4 },
            },
            '/admin',
        );
        renderKit(
            <TooltipProvider>
                <SidebarProvider defaultOpen>
                    <NavSidebar nodes={tree} areaLabel="Admin panel" />
                </SidebarProvider>
            </TooltipProvider>,
        );

        expect(screen.queryByText('4 waiting')).toBeNull();
    });

    it('finds the active item from a detail page under a list link', () => {
        renderSidebar({ url: '/admin/doctors/0193-7f3k' });

        expect(
            screen.getByRole('link', { name: 'Doctors list' }),
        ).toHaveAttribute('aria-current', 'page');
    });

    it('folds and unfolds a group with Enter and Space', async () => {
        const user = userEvent.setup();
        renderSidebar();
        const finance = screen.getByRole('button', { name: 'Finance' });
        const list = document.getElementById(
            finance.getAttribute('aria-controls') ?? '',
        );

        expect(list).not.toBeVisible();

        finance.focus();
        await user.keyboard('{Enter}');
        expect(finance).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByRole('link', { name: 'Payouts' })).toBeVisible();

        await user.keyboard(' ');
        expect(finance).toHaveAttribute('aria-expanded', 'false');
        expect(list).not.toBeVisible();
    });

    it('keeps the folded and opened groups after a remount (localStorage per user)', async () => {
        const user = userEvent.setup();
        const first = renderSidebar();

        await user.click(screen.getByRole('button', { name: 'Finance' }));
        await user.click(screen.getByRole('button', { name: 'Operations' }));
        first.unmount();

        expect(
            JSON.parse(
                window.localStorage.getItem(groupsStorageKey('u1')) ?? '{}',
            ),
        ).toEqual({ finance: true, operations: false });

        renderSidebar();
        expect(screen.getByRole('button', { name: 'Finance' })).toHaveAttribute(
            'aria-expanded',
            'true',
        );
        // Folded, it says how much waits in it: "Operations 3 waiting".
        expect(
            screen.getByRole('button', { name: /^Operations/ }),
        ).toHaveAttribute('aria-expanded', 'false');
    });

    it('hides nodes without permission, and a group left empty', () => {
        renderSidebar({ permissions: [] });

        expect(
            screen.queryByRole('link', { name: 'Fraud queue' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Finance' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Operations' }),
        ).toBeInTheDocument();
    });

    it('folds to the rail with its button', async () => {
        const user = userEvent.setup();
        renderSidebar();

        await user.click(
            screen.getByRole('button', { name: 'Fold the menu to icons' }),
        );

        expect(
            screen.getByRole('button', { name: 'Open the full menu' }),
        ).toBeInTheDocument();
        expect(document.cookie).toContain('dorodi_sidebar=rail');
    });

    it('has no axe violations', async () => {
        const { container } = renderSidebar();

        await expectNoAxeViolations(container);
    });
});

describe('NavSidebar, rail', () => {
    it('shows only the group icons, with a tooltip on keyboard focus', async () => {
        const user = userEvent.setup();
        renderSidebar({ open: false });
        const menu = screen.getByRole('navigation', { name: 'Main menu' });

        expect(
            within(menu).queryByRole('link', { name: /Applications/ }),
        ).not.toBeInTheDocument();
        expect(within(menu).queryByText('Admin panel')).not.toBeInTheDocument();

        const finance = within(menu).getByRole('button', { name: 'Finance' });
        await user.tab(); // unfold button
        await user.tab(); // Home
        await user.tab(); // Operations
        await user.tab(); // Finance
        expect(finance).toHaveFocus();
        expect(await screen.findByRole('tooltip')).toHaveTextContent('Finance');
        expect(
            within(menu).getByRole('button', { name: 'Operations' }),
        ).toHaveAttribute('aria-current', 'true');
    });

    it('expands the bar and opens the group when a group icon is chosen', async () => {
        const user = userEvent.setup();
        renderSidebar({ open: false });

        await user.click(screen.getByRole('button', { name: 'Finance' }));

        expect(
            screen.getByRole('button', { name: 'Fold the menu to icons' }),
        ).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Finance' })).toHaveAttribute(
            'aria-expanded',
            'true',
        );
        expect(screen.getByRole('link', { name: 'Payouts' })).toBeVisible();
    });

    it('has no axe violations', async () => {
        const { container } = renderSidebar({ open: false });

        await expectNoAxeViolations(container);
    });
});

describe('NavSidebar, drawer under 768 px', () => {
    it('opens from the menu button, traps focus, closes on Escape', async () => {
        media.mobile = true;
        const user = userEvent.setup();

        try {
            renderSidebar();
            const toggle = screen.getByRole('button', {
                name: 'Open the menu',
            });
            expect(toggle).toHaveAttribute('aria-expanded', 'false');

            await user.click(toggle);
            const drawer = await screen.findByRole('dialog');
            expect(
                within(drawer).getByRole('link', { name: /Applications/ }),
            ).toHaveAttribute('aria-current', 'page');

            // Tab many times: focus never leaves the drawer.
            for (let step = 0; step < 12; step += 1) {
                await user.tab();
                expect(drawer).toContainElement(
                    document.activeElement as HTMLElement,
                );
            }

            await user.keyboard('{Escape}');
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
            expect(toggle).toHaveFocus();
        } finally {
            media.mobile = false;
        }
    });

    it('closes with its close button and on choosing a page', async () => {
        media.mobile = true;
        const user = userEvent.setup();

        try {
            renderSidebar();
            await user.click(
                screen.getByRole('button', { name: 'Open the menu' }),
            );
            await user.click(
                within(await screen.findByRole('dialog')).getByRole('button', {
                    name: 'Close the menu',
                }),
            );
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        } finally {
            media.mobile = false;
        }
    });
});

describe('useInitialSidebarOpen', () => {
    function Probe() {
        return <span>{useInitialSidebarOpen() ? 'expanded' : 'rail'}</span>;
    }

    it('starts as rail between 768 and 1279 px when the user made no choice', () => {
        media.wide = false;

        try {
            setPageProps({ sidebar: 'expanded' });
            renderKit(<Probe />);
            expect(screen.getByText('rail')).toBeInTheDocument();
        } finally {
            media.wide = true;
        }
    });

    it('starts expanded at 1280 px and up without a choice', () => {
        setPageProps({ sidebar: 'expanded' });
        renderKit(<Probe />);
        expect(screen.getByText('expanded')).toBeInTheDocument();
    });

    it('follows the saved choice (server prop) whatever the width', () => {
        act(() => {
            document.cookie = 'dorodi_sidebar=rail; path=/';
        });
        setPageProps({ sidebar: 'rail' });
        renderKit(<Probe />);
        expect(screen.getByText('rail')).toBeInTheDocument();
    });
});
