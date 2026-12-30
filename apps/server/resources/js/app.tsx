import { createInertiaApp } from '@inertiajs/react';
import { initializeTheme } from '@/hooks/use-appearance';
import { currentBrandName } from '@/kit/theme/brand-theme';
import { wordSurfaceOf } from '@/kit/i18n/area-of-page';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import { keepSwitchesOnBack } from '@/kit/theme/switch-cookies';
import { loadStylesOf } from '@/lib/area-styles';
import { loadOtherAreas, loadOtherAreasOnTheWay } from '@/lib/other-areas';
import { escapeHtml, siteHead } from '@/site/server-head';
import type { Locale } from '@/types/ui-kit';
import type { PageModule } from '@/work-areas';

// The pages of the website, and the error page of every area. All others: work-areas.ts.
const sitePages = import.meta.glob<PageModule>([
    './pages/website/*.tsx',
    './pages/error.tsx',
    '!./pages/**/*.test.tsx',
]);

async function loadPage(name: string): Promise<PageModule> {
    const file = `./pages/${name}.tsx`;
    const load =
        sitePages[file] ?? (await (await loadOtherAreas()).workPage(name));

    if (!load) {
        throw new Error(`Page not found: ${name}`);
    }

    return load();
}

loadOtherAreasOnTheWay();
// Before the app starts: a Back from another site tells its `navigate` while the app mounts.
keepSwitchesOnBack();

void createInertiaApp({
    resolve: async (name, page) => {
        // The page, the words and the styles of its area come together, so that no page shows without them.
        const locale: Locale =
            page?.props.prefs.locale ??
            (document.documentElement.lang === 'en' ? 'en' : 'bn');
        const surface = wordSurfaceOf(name);
        const [module] = await Promise.all([
            loadPage(name),
            preloadMessages(locale, surface),
            loadStylesOf(name),
            // Two pages of an account wear the frame of the website: without this file they would show keys in place of words.
            surface === 'site' ? undefined : loadOtherAreas(),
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
