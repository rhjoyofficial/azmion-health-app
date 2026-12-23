// The head in a real browser (plan-WP-10 decision 11): app.tsx with the real Inertia, a click on a link of the
// menu and the Back of the browser. Only the server is played. app-head.test.tsx holds the rarer cases.
import { http } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import {
    headBrand,
    headCases,
    managedTags,
    readTags,
} from '@/kit/test/head-tags';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { siteProps } from '@/kit/test/site-props';

// The setup file replaces Inertia; this test is about the real one.
vi.unmock('@inertiajs/react');
vi.mock('@laravel/echo-react', () => ({ configureEcho: () => undefined }));

const startUrl = window.location.href;

afterEach(() => {
    window.history.replaceState(null, '', startUrl);
});

const { full, bare } = headCases;
const content = siteContentProps('en');
const PAGES = {
    '/en': {
        component: 'website/home',
        props: { ...content.home, seo: full.seo },
    },
    '/en/faq': {
        component: 'website/faq',
        props: { ...content.faq, seo: bare.seo },
    },
};

function serve(path: string) {
    const { component, props } = PAGES[path as keyof typeof PAGES];

    return {
        component,
        url: path,
        version: null,
        props: { ...siteProps('en'), ...props },
    };
}

async function headIs({ seo, tags }: typeof full) {
    const inOrder = (list: object[]) =>
        list.map((tag) => JSON.stringify(tag)).sort();
    const wanted = readTags(tags).filter(({ tag }) => tag !== 'title');

    await expect
        .poll(() => inOrder(managedTags()), { timeout: 20_000 })
        .toEqual(inOrder(wanted));
    expect(document.title).toBe(`${seo.title} - ${headBrand}`);
    expect(document.querySelectorAll('title')).toHaveLength(1);
}

const heading = (name: string) =>
    screen.findByRole('heading', { level: 1, name }, { timeout: 20_000 });

it('title, description, canonical and og are right on page A, on page B after a click, and after Back', async () => {
    await browser.viewport(1440, 900);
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
    document.querySelectorAll('title').forEach((title) => title.remove());
    document.head.insertAdjacentHTML('beforeend', full.tags.join('\n'));
    const data = document.createElement('script');
    data.type = 'application/json';
    data.dataset.page = 'app';
    data.textContent = JSON.stringify(serve('/en'));
    const place = document.createElement('div');
    place.id = 'app';
    document.body.append(data, place);

    await import('./app');
    await heading(content.home.hero!.headline);
    await headIs(full);

    await userEvent.click(
        document.querySelector<HTMLElement>('header a[href="/en/faq"]')!,
    );
    await heading(content.faq.seo.title);
    expect(window.location.pathname).toBe('/en/faq');
    await headIs(bare);

    window.history.back();
    await heading(content.home.hero!.headline);
    expect(window.location.pathname).toBe('/en');
    await headIs(full);
});
