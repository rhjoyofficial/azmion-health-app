// app.tsx itself, with the real Inertia: the tags of the head follow a click inside the website, a page
// without them and Back (plan-WP-10 decision 11). One test: the router and the history belong to the document.
import { http, router } from '@inertiajs/react';
import { screen, waitFor } from '@testing-library/react';
import { expect, it, vi } from 'vite-plus/test';
import {
    headBrand,
    headCases,
    managedTags,
    readTags,
} from '@/kit/test/head-tags';
import { progressBarIsGone } from '@/kit/test/progress-bar';
import { messagesFor } from '@/kit/test/render';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { siteProps } from '@/kit/test/site-props';

// The setup file replaces Inertia; this test is about the real one.
vi.mock('@inertiajs/react', (importOriginal) => importOriginal());
vi.mock('@laravel/echo-react', () => ({ configureEcho: () => undefined }));

const { full, bare } = headCases;
const content = siteContentProps('en');
const shared = siteProps('en');
const ODD_BRAND = 'Dorodi </title><i> &amp; Co';

const PAGES: Record<string, { component: string; props: object }> = {
    '/en': {
        component: 'website/home',
        props: { ...content.home, seo: full.seo },
    },
    '/en/faq': {
        component: 'website/faq',
        props: { ...content.faq, seo: bare.seo },
    },
    '/account/freeze': {
        component: 'website/freeze',
        props: {
            state: 'invalid',
            actions: { home: '/en' },
            brand: { ...shared.brand, name: ODD_BRAND },
        },
    },
};

function serve(path: string) {
    const { component, props } = PAGES[path]!;

    return {
        component,
        url: path,
        version: null,
        props: { ...shared, ...props },
    };
}

const withoutTitle = (tags: string[]) =>
    readTags(tags).filter(({ tag }) => tag !== 'title');
/** In the order of their marks: a tag that comes back is put at the end of the head. */
const sorted = (tags: ReturnType<typeof managedTags>) =>
    tags.map((tag) => JSON.stringify(tag)).sort();

async function headIs(title: string, tags: string[]) {
    await waitFor(
        () => {
            expect(document.title).toBe(`${title} - ${headBrand}`);
            expect(sorted(managedTags())).toEqual(sorted(withoutTitle(tags)));
        },
        { timeout: 20_000 },
    );
    expect(document.querySelectorAll('title')).toHaveLength(1);
}

it('keeps the head right on a visit, on a page without it and on Back', async () => {
    // The app draws by itself here, not inside a test helper.
    (
        globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
    ).IS_REACT_ACT_ENVIRONMENT = false;
    vi.spyOn(window, 'scrollTo').mockImplementation(() => undefined);
    http.setClient({
        request: ({ url }) =>
            Promise.resolve({
                status: 200,
                headers: { 'x-inertia': 'true' },
                data: JSON.stringify(
                    serve(new URL(url, window.location.href).pathname),
                ),
            }),
    });
    document.documentElement.lang = 'en';
    window.history.replaceState(null, '', '/en');
    // What Blade prints, and a tag of the layout that is not Inertia's.
    document.head.innerHTML = `<link rel="icon" href="/favicon.ico">${full.tags.join('\n')}`;
    const printed = document.head.querySelector('[data-inertia="canonical"]');
    const page = document.createElement('script');
    page.type = 'application/json';
    page.dataset.page = 'app';
    page.textContent = JSON.stringify(serve('/en'));
    const place = document.createElement('div');
    place.id = 'app';
    document.body.append(page, place);

    await import('./app');
    await screen.findByRole(
        'heading',
        { level: 1, name: content.home.hero!.headline },
        { timeout: 20_000 },
    );
    await headIs(full.seo.title, full.tags);
    // Taken over, not printed a second time.
    expect(document.head.querySelector('[data-inertia="canonical"]')).toBe(
        printed,
    );

    router.visit('/en/faq');
    await headIs(bare.seo.title, bare.tags);

    window.history.back();
    await headIs(full.seo.title, full.tags);

    // A page of another surface has no such tags; its title keeps an odd brand name as text.
    router.visit('/account/freeze');
    await waitFor(
        () => {
            expect(document.title).toBe(
                `${messagesFor('en')['auth.freeze.title']} - ${ODD_BRAND}`,
            );
            expect(managedTags()).toEqual([]);
        },
        { timeout: 20_000 },
    );
    expect(document.head.querySelector('[rel="icon"]')).not.toBeNull();
    await progressBarIsGone();
}, 90_000);
