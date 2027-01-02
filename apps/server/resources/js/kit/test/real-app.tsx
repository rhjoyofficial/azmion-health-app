// The app as app.tsx starts it, with the REAL client of Inertia and only the server played (playServer). For what no stand-in can
// show: where a new page opens, what has the focus, what "Back" does. One start for each test file: Inertia listens to the
// window for as long as the file runs, so a file goes from page to page with openPage() instead of starting again.
//
// The test file calls vi.unmock('@inertiajs/react') itself.
import { createInertiaApp, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import { expect, vi } from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import { wordSurfaceOf } from '@/kit/i18n/area-of-page';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import type { Locale } from '@/types/ui-kit';
import { areaOfThisTest } from './area-words';

type Look = { locale?: Locale; largeText?: boolean };

/** A page as the server sends it, with the shared props of every page. */
export function serverPage(
    component: string,
    url: string,
    props: object = {},
    { locale = 'en', largeText = false }: Look = {},
) {
    return {
        component,
        url,
        version: null,
        encryptHistory: true,
        clearHistory: false,
        flash: {},
        props: {
            errors: {},
            auth: { user: { id: 'u1', name: 'রহিমা খাতুন' }, permissions: [] },
            sidebar: 'expanded',
            sampleMode: false,
            brand: {
                name_en: 'Dorodi',
                name_bn: 'দরদী',
                name: locale === 'bn' ? 'দরদী' : 'Dorodi',
                logo_url: '/brand/dorodi-mark-full-colour.svg',
                css_vars: {},
                version: 'design',
            },
            prefs: {
                locale,
                locales: ['bn', 'en'],
                digits: locale === 'bn' ? 'bangla' : 'latin',
                number_grouping: 'lakh',
                large_text: largeText,
                low_data: false,
                theme: 'light',
            },
            ...props,
        },
    };
}

export async function startApp(
    pages: Record<string, unknown>,
    first: ReturnType<typeof serverPage>,
): Promise<void> {
    await Promise.all([
        preloadMessages('bn', areaOfThisTest()),
        preloadMessages('en', areaOfThisTest()),
    ]);

    const mount = document.createElement('div');
    mount.id = 'app';
    document.body.append(mount);
    window.history.replaceState(null, '', first.url);
    await createInertiaApp({
        page: first as never,
        // As in app.tsx: a page of another area comes with its words, never before them.
        resolve: async (name, page) => {
            await preloadMessages(
                page?.props.prefs.locale ?? 'en',
                wordSurfaceOf(name),
            );

            return pages[name] as never;
        },
        layout: () => KitRoot,
        progress: false,
        setup: ({ App, props }) => {
            // Not the render() of the testing library: it would take the app away after the first test of a file, and the client
            // of Inertia starts only once in a page.
            createRoot(mount).render(
                <TooltipProvider delayDuration={0}>
                    <App {...props} />
                </TooltipProvider>,
            );
        },
    });
    // The client can be asked for another page from now on.
    await vi.waitFor(() => expect(mount.childElementCount).toBeGreaterThan(0));
    await document.fonts.ready;
}

/** Goes there as a menu link does, and waits until the page is drawn. */
export async function openPage(url: string): Promise<void> {
    await new Promise<void>((resolve) => {
        router.visit(url, { onFinish: () => resolve() });
    });
    expect(window.location.pathname).toBe(new URL(url, 'http://x').pathname);
}

/** Two frames: Inertia puts the place of a page back in the next one. */
export const drawn = () =>
    new Promise<void>((resolve) =>
        requestAnimationFrame(() => requestAnimationFrame(() => resolve())),
    );
