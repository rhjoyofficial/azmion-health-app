// The five layouts (plan-WP-06 decision 22): each has the skip link as the first Tab stop, a
// <header>, a labelled <nav>, <main id="main"> holding the page, the banner slot; the work areas
// carry the CR-15 sidebar, the admin the SAMPLE DATA ribbon, the lite layout at most 6 links.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { CalendarDays, House, Wallet } from 'lucide-react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import { ActingForBar } from '@/kit/navigation/bars';
import type { NavNode } from '@/kit/navigation/nav-tree';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { LiteLayout } from './lite-layout';
import { PageStateBlock, pageStates } from './slots';
import type { PageState } from './slots';
import { WebsiteLayout } from './website-layout';
import {
    AdminLayout,
    ConsoleLayout,
    PatientWebLayout,
} from './work-area-layouts';

vi.hoisted(() => {
    window.matchMedia = ((query: string) => ({
        matches: !query.includes('max-width'),
        media: query,
        onchange: null,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
        addListener: () => undefined,
        removeListener: () => undefined,
        dispatchEvent: () => false,
    })) as unknown as typeof window.matchMedia;
    window.ResizeObserver ??= class {
        observe() {}
        unobserve() {}
        disconnect() {}
    } as unknown as typeof ResizeObserver;
});

const nav: NavNode[] = [
    {
        key: 'home',
        labelKey: 'nav.console.today',
        icon: House,
        href: '/console',
    },
    {
        key: 'schedule',
        labelKey: 'nav.console.schedule',
        icon: CalendarDays,
        href: '/console/schedule',
    },
    {
        key: 'finance',
        labelKey: 'nav.admin.finance',
        icon: Wallet,
        children: [
            {
                key: 'payouts',
                labelKey: 'nav.admin.payouts',
                href: '/admin/finance/payouts',
            },
        ],
    },
];

const user = { name: 'Sadia Islam', role: 'Doctor' };

function setProps(extra: Record<string, unknown> = {}, url = '/console') {
    setPageProps(
        {
            prefs: {
                locale: 'en',
                locales: ['bn', 'en'],
                digits: 'latin',
                number_grouping: 'lakh',
                large_text: false,
                low_data: false,
                theme: 'light',
            },
            auth: { user: { id: 'u1' }, permissions: [] },
            sidebar: 'expanded',
            sampleMode: false,
            ...extra,
        },
        url,
    );
}

beforeEach(() => setProps());

function page() {
    return <p>Page body</p>;
}

const layouts = {
    website: () => <WebsiteLayout signInHref="/login">{page()}</WebsiteLayout>,
    patient: () => (
        <PatientWebLayout title="Home" nav={nav} user={user}>
            {page()}
        </PatientWebLayout>
    ),
    console: () => (
        <ConsoleLayout
            title="Today"
            nav={nav}
            user={user}
            notifications={{ href: '/console/notifications', count: 1 }}
        >
            {page()}
        </ConsoleLayout>
    ),
    admin: () => (
        <AdminLayout title="Dashboard" nav={nav} user={user}>
            {page()}
        </AdminLayout>
    ),
    lite: () => (
        <LiteLayout title="Assist a patient" subtitle="Morium Khatun" nav={nav}>
            {page()}
        </LiteLayout>
    ),
};

describe.each(Object.entries(layouts))('%s layout', (_name, Layout) => {
    it('has the skip link first, a header, a labelled nav and main#main with the page', async () => {
        const tester = userEvent.setup();
        const { container } = renderKit(
            <TooltipProvider>
                <Layout />
            </TooltipProvider>,
        );

        await tester.tab();
        expect(
            screen.getByRole('link', { name: 'Skip to main content' }),
        ).toHaveFocus();
        expect(screen.getByRole('banner')).toBeInTheDocument();
        expect(screen.getAllByRole('navigation').length).toBeGreaterThan(0);
        for (const navigation of screen.getAllByRole('navigation')) {
            expect(navigation).toHaveAccessibleName();
        }
        const main = screen.getByRole('main');
        expect(main).toHaveAttribute('id', 'main');
        expect(within(main).getByText('Page body')).toBeInTheDocument();
        expect(
            container.querySelector('[data-slot="layout-banners"]'),
        ).not.toBeNull();
        await expectNoAxeViolations(container);
    });
});

describe('work-area layouts', () => {
    it('console: the sidebar, the title as h1, search and notifications', () => {
        renderKit(<TooltipProvider>{layouts.console()}</TooltipProvider>);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Today' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('navigation', { name: 'Main menu' }),
        ).toBeInTheDocument();
        expect(screen.getByText('Doctor console')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Today' })).toHaveAttribute(
            'aria-current',
            'page',
        );
        expect(screen.getByRole('search')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Notifications, 1 unread' }),
        ).toBeInTheDocument();
    });

    it('admin: the SAMPLE DATA ribbon follows the sampleMode shared prop', () => {
        setProps({ sampleMode: true }, '/admin');
        renderKit(<TooltipProvider>{layouts.admin()}</TooltipProvider>);

        expect(screen.getByText('Sample data')).toBeInTheDocument();
        expect(screen.getByText('Admin panel')).toBeInTheDocument();
    });

    it('patient web: the person picker in the top bar and the acting-for bar above the page', () => {
        renderKit(
            <TooltipProvider>
                <PatientWebLayout
                    title="Home"
                    nav={nav}
                    user={user}
                    accountSwitcher={
                        <button type="button">Rahima (you)</button>
                    }
                    actingFor={<ActingForBar kind="guardian" name="Ayesha" />}
                >
                    {page()}
                </PatientWebLayout>
            </TooltipProvider>,
        );

        expect(
            within(screen.getByRole('banner')).getByRole('button', {
                name: 'Rahima (you)',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByText('You are acting for Ayesha as their guardian'),
        ).toBeInTheDocument();
    });

    it('starts as rail between 768 and 1279 px without a saved choice', () => {
        const wide = window.matchMedia;
        window.matchMedia = ((query: string) => ({
            matches: false,
            media: query,
            addEventListener: () => undefined,
            removeEventListener: () => undefined,
        })) as unknown as typeof window.matchMedia;

        try {
            renderKit(<TooltipProvider>{layouts.console()}</TooltipProvider>);
            expect(
                screen.getByRole('button', { name: 'Open the full menu' }),
            ).toBeInTheDocument();
        } finally {
            window.matchMedia = wide;
        }
    });
});

describe('website layout', () => {
    it('has the top menu (no sidebar) and the footer', () => {
        renderKit(layouts.website());

        expect(
            screen.getByRole('navigation', { name: 'Website menu' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('navigation', { name: 'Main menu' }),
        ).not.toBeInTheDocument();
        expect(screen.getByRole('contentinfo')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Low data' }),
        ).toBeInTheDocument();
    });
});

describe('lite layout', () => {
    it('shows at most 6 flat links and opens them in a sheet on a phone', async () => {
        const tester = userEvent.setup();
        const many: NavNode[] = Array.from({ length: 8 }, (_, index) => ({
            key: `item-${index}`,
            labelKey: 'nav.lite.help',
            href: `/hw/${index}`,
        }));
        const error = vi
            .spyOn(console, 'error')
            .mockImplementation(() => undefined);

        renderKit(
            <LiteLayout title="Assist a patient" nav={many}>
                {page()}
            </LiteLayout>,
        );
        expect(error).toHaveBeenCalled();
        error.mockRestore();

        const row = screen.getByRole('navigation', { name: 'Menu' });
        expect(within(row).getAllByRole('link')).toHaveLength(6);

        await tester.click(
            screen.getByRole('button', { name: 'Open the menu' }),
        );
        const sheet = await screen.findByRole('dialog', { name: 'Menu' });
        expect(within(sheet).getAllByRole('link')).toHaveLength(6);
    });
});

describe('PageStateBlock', () => {
    it.each(pageStates)('%s', (state: PageState) => {
        renderKit(
            <PageStateBlock state={state} onRetry={() => undefined}>
                <p>Filled body</p>
            </PageStateBlock>,
        );

        const filled = screen.queryByText('Filled body');

        if (state === 'filled' || state === 'partial') {
            expect(filled).toBeInTheDocument();
        } else {
            expect(filled).not.toBeInTheDocument();
        }

        if (state === 'error') {
            expect(
                screen.getByRole('button', { name: 'Try again' }),
            ).toBeInTheDocument();
        }

        if (state === 'loading') {
            expect(screen.getByRole('status')).toHaveAttribute(
                'aria-busy',
                'true',
            );
        }
    });
});
