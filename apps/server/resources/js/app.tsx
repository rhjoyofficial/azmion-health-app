import { createInertiaApp } from '@inertiajs/react';
import type { ComponentType } from 'react';
import { initializeTheme } from '@/hooks/use-appearance';
import { currentBrandName } from '@/kit/theme/brand-theme';
import { wordSurfaceOf } from '@/kit/i18n/surfaces';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import { keepSwitchesOnBack } from '@/kit/theme/switch-cookies';
import { loadStylesOf } from '@/lib/area-styles';
import { escapeHtml, siteHead } from '@/site/server-head';
import type { Locale } from '@/types/ui-kit';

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

// Before the app starts: a Back from another site tells its `navigate` while the app mounts.
keepSwitchesOnBack();

void createInertiaApp({
    resolve: async (name, page) => {
        const load =
            pages[`./pages/${name}.tsx`] ?? devPages[`./pages/${name}.tsx`];

        if (!load) {
            throw new Error(`Page not found: ${name}`);
        }

        // The page, the words and the styles of its area come together, so that no page shows without them.
        const locale: Locale =
            page?.props.prefs.locale ??
            (document.documentElement.lang === 'en' ? 'en' : 'bn');
        const [module] = await Promise.all([
            load(),
            preloadMessages(locale, wordSurfaceOf(name)),
            loadStylesOf(name),
        ]);

        return module.default;
    },
    // Inertia hands the title over as HTML and takes HTML back.
    title: (title) => {
        const brand = escapeHtml(currentBrandName());

        return title ? `${title} - ${brand}` : brand;
    },
    serverHead: siteHead,
    // Every page renders its own kit layout inside KitRoot; the starter shell is gone (plan-WP-09 decision 47).
    layout: () => KitRoot,
    strictMode: true,
    progress: {
        color: 'var(--surface-primary)',
    },
});

// This will set light / dark mode on load...
initializeTheme();
