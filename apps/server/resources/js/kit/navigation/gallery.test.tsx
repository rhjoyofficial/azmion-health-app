// The gallery section and the five layout demo pages of group N render in both languages with no
// axe violation (the dev gallery is where Joy and the verifier review the kit, plan-WP-06 29).
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import AdminLayoutDemo from '@/pages/dev/ui-kit/layouts/admin';
import ConsoleLayoutDemo from '@/pages/dev/ui-kit/layouts/console';
import LiteLayoutDemo from '@/pages/dev/ui-kit/layouts/lite';
import PatientLayoutDemo from '@/pages/dev/ui-kit/layouts/patient';
import WebsiteLayoutDemo from '@/pages/dev/ui-kit/layouts/website';
import NavigationSection from '@/pages/dev/ui-kit/sections/navigation';

function props(locale: 'bn' | 'en') {
    setPageProps(
        {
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
        },
        '/dev/ui-kit',
    );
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
