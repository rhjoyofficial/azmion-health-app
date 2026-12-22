// What every Account page and kit/accounts test shares (plan-WP-08 group E): the four looks an axe
// check runs in (bn and en, Light and Night), the signed-in shared props, and the small props that
// repeat on every page (the tabs, the step-up data). Test files only: no page imports this.
import { afterEach, beforeEach } from 'vite-plus/test';
import { setPageProps } from '@/kit/test/setup';
import type {
    AccountStepUp,
    AccountTab,
    AccountTabKey,
} from '@/types/accounts-pages';

export const looks = [
    ['en', 'light'],
    ['en', 'night'],
    ['bn', 'light'],
    ['bn', 'night'],
] as const;

export type Look = (typeof looks)[number];

/** Night is the `dark` class on <html>, as KitRoot sets it; call `useLooks()` once per file to undo it. */
export function wear(theme: Look[1]): void {
    document.documentElement.classList.toggle('dark', theme === 'night');
}

export function useLooks(): void {
    afterEach(() => {
        document.documentElement.classList.remove('dark');
    });
}

/** The shared props of a signed-in patient page (SharedUiProps), with Inertia `errors` and extras. */
export function signedIn(
    extra: Record<string, unknown> = {},
    url = '/app/account',
): void {
    setPageProps(
        {
            auth: {
                user: { id: 'u1', name: 'Rahima Begum' },
                permissions: [],
            },
            sidebar: 'expanded',
            sampleMode: false,
            ...extra,
        },
        url,
    );
}

const tabKeys: AccountTabKey[] = [
    'profile',
    'family',
    'caregivers',
    'sharing',
    'access_log',
    'consents',
    'data_rights',
    'preferences',
    'security',
];

export const tabs: AccountTab[] = tabKeys.map((key) => ({
    key,
    href: `/app/tab/${key}`,
}));

export const stepUp: AccountStepUp = {
    url: '/app/step-up',
    method: 'pin',
    minutes: 10,
};

/**
 * What the page brought into view, as text, in order. jsdom has no scrollIntoView of its own: call
 * this once in a `describe`; it puts one there for each test and takes it away again.
 */
export function useBroughtIntoView(): string[] {
    const seen: string[] = [];

    beforeEach(() => {
        seen.length = 0;
        Element.prototype.scrollIntoView = function (this: Element) {
            seen.push(this.textContent ?? '');
        };
    });
    afterEach(() => {
        Reflect.deleteProperty(Element.prototype, 'scrollIntoView');
    });

    return seen;
}
