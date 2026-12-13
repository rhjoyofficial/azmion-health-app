// The gallery section and the five layout demo pages of group N render in both languages with no
// axe violation (the dev gallery is where Joy and the verifier review the kit, plan-WP-06 29).
import { screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import AdminLayoutDemo from '@/pages/dev/ui-kit/layouts/admin';
import ConsoleLayoutDemo from '@/pages/dev/ui-kit/layouts/console';
import LiteLayoutDemo from '@/pages/dev/ui-kit/layouts/lite';
import PatientLayoutDemo from '@/pages/dev/ui-kit/layouts/patient';
import WebsiteLayoutDemo from '@/pages/dev/ui-kit/layouts/website';
import NavigationSection from '@/pages/dev/ui-kit/sections/navigation';

// Inertia's <Head> needs the app's head manager; the demo pages render it, the test does not. A
// test-file mock replaces the setup file's, so usePage and router are stubbed here as well.
const page = vi.hoisted(() => ({
    current: {
        component: 'dev/ui-kit',
        url: '/dev/ui-kit',
        props: {} as Record<string, unknown>,
    },
}));

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: () => null,
    usePage: () => page.current,
    router: {
        get: vi.fn(),
        post: vi.fn(),
        visit: vi.fn(),
        reload: vi.fn(),
        on: vi.fn(() => () => undefined),
    },
}));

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

function props(locale: 'bn' | 'en') {
    page.current.props = {
        errors: {},
        prefs: {
            locale,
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
    };
}

describe.each(['en', 'bn'] as const)('gallery, %s', (locale) => {
    it('navigation section', async () => {
        props(locale);
        const { container } = renderKit(
            <TooltipProvider>
                <main>
                    <NavigationSection />
                </main>
            </TooltipProvider>,
            { locale },
        );

        expect(
            container.querySelectorAll('[data-slot="sidebar"]'),
        ).toHaveLength(3);
        await expectNoAxeViolations(container);
    });

    it.each([
        ['website', WebsiteLayoutDemo],
        ['patient', PatientLayoutDemo],
        ['console', ConsoleLayoutDemo],
        ['admin', AdminLayoutDemo],
        ['lite', LiteLayoutDemo],
    ] as const)('%s layout page in every state', async (_name, Page) => {
        for (const state of [
            'filled',
            'empty',
            'loading',
            'error',
            'partial',
            'offline',
        ]) {
            props(locale);
            const { container, unmount } = renderKit(
                <TooltipProvider>
                    <Page state={state} switches={{ lang: locale }} />
                </TooltipProvider>,
                { locale },
            );

            expect(screen.getByRole('main')).toHaveAttribute('id', 'main');
            await expectNoAxeViolations(container);
            unmount();
        }
    });
});
