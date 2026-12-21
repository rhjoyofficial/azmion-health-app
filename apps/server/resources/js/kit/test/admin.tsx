// Test helpers of the WP-09 admin pages (group F): the shared props of a signed-in admin page,
// the four looks every page is checked in (bn and en, Light and Night), and the theme switch.
// Night is the `dark` class on <html>, as KitRoot sets it.
import { afterEach } from 'vite-plus/test';
import type { Locale } from '@/kit/i18n/i18n';
import type { AdminStepUp } from '@/kit/layouts/admin-page';
import { setPageProps } from '@/kit/test/setup';

export type Look = { locale: Locale; theme: 'light' | 'night' };

/** The four looks of spec/06 for an admin page: en and bn, Light and Night. */
export const LOOKS: readonly Look[] = [
    { locale: 'en', theme: 'light' },
    { locale: 'bn', theme: 'light' },
    { locale: 'en', theme: 'night' },
    { locale: 'bn', theme: 'night' },
];

/** A readable name for `describe.each` / `it.each`. */
export function lookName(look: Look): string {
    return `${look.locale}, ${look.theme}`;
}

export function applyTheme(theme: Look['theme']): void {
    document.documentElement.classList.toggle('dark', theme === 'night');
}

afterEach(() => {
    document.documentElement.classList.remove('dark');
});

/** The shared props of a signed-in admin page (SharedUiProps), with the URL the page is on. */
export function setAdminPage(
    url: string,
    {
        permissions = [],
        sampleMode = false,
        name = 'Rafiq Hasan',
        stepUp = null,
        errors = {},
        extra = {},
    }: {
        permissions?: string[];
        sampleMode?: boolean;
        name?: string;
        stepUp?: AdminStepUp | null;
        errors?: Record<string, string>;
        extra?: Record<string, unknown>;
    } = {},
): void {
    setPageProps(
        {
            auth: { user: { id: 'u-admin', name }, permissions },
            sidebar: 'expanded',
            sampleMode,
            stepUp,
            errors,
            ...extra,
        },
        url,
    );
}

/** A page-mode ListQuery envelope around some rows (the shape every admin table gets). */
export function pageOf<T>(
    data: T[],
    { page = 1, limit = 20, total = data.length } = {},
) {
    return {
        data,
        meta: {
            page,
            limit,
            total,
            last_page: Math.max(1, Math.ceil(total / limit)),
        },
        links: { first: null, last: null, prev: null, next: null },
    };
}
