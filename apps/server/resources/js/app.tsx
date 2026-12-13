import { createInertiaApp } from '@inertiajs/react';
import type { ComponentType } from 'react';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import { currentBrandName } from '@/kit/theme/brand-theme';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import AppLayout from '@/layouts/app-layout';
import type { Locale } from '@/types/ui-kit';
import { configureEcho } from '@laravel/echo-react';

configureEcho({
    broadcaster: 'reverb',
});

type PageModule = { default: ComponentType };

// R11: the dev gallery pages ship only in a build made with VITE_DEV_UI_KIT=true. The message log
// (AD-61, plan-WP-07 R22) ships in every build: its route exists only on a developer PC in sample mode.
const pages = import.meta.glob<PageModule>([
    './pages/**/*.tsx',
    '!./pages/**/*.test.tsx',
    '!./pages/dev/ui-kit.tsx',
    '!./pages/dev/ui-kit/**',
]);
const devPages =
    import.meta.env.VITE_DEV_UI_KIT === 'true'
        ? import.meta.glob<PageModule>([
              './pages/dev/**/*.tsx',
              '!./pages/dev/**/*.test.tsx',
          ])
        : {};

// The server rendered <html lang>; load that language's words before the first paint.
const firstLocale: Locale =
    document.documentElement.lang === 'en' ? 'en' : 'bn';
await preloadMessages(firstLocale);

void createInertiaApp({
    resolve: async (name) => {
        const load =
            pages[`./pages/${name}.tsx`] ?? devPages[`./pages/${name}.tsx`];

        if (!load) {
            throw new Error(`Page not found: ${name}`);
        }

        return (await load()).default;
    },
    title: (title) =>
        title ? `${title} - ${currentBrandName()}` : currentBrandName(),
    layout: (name) => {
        switch (true) {
            // Sign-in and security pages (plan-WP-07) render their own WP-06 kit layout.
            case name === 'welcome' ||
                name === 'error' ||
                name.startsWith('dev/') ||
                name.startsWith('website/') ||
                name.startsWith('patient/') ||
                name.startsWith('console/') ||
                name.startsWith('admin/'):
                return KitRoot;
            default:
                return [KitRoot, AppLayout];
        }
    },
    strictMode: true,
    withApp(app) {
        return <TooltipProvider delayDuration={0}>{app}</TooltipProvider>;
    },
    progress: {
        color: 'var(--surface-primary)',
    },
});

// This will set light / dark mode on load...
initializeTheme();
