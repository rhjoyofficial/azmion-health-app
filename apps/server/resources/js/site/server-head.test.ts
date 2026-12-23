// The tags the browser half makes are the tags Blade prints (plan-WP-10 decision 11).
import type { Page } from '@inertiajs/core';
import { expect, it } from 'vite-plus/test';
import { headBrand, headCases, readTags } from '@/kit/test/head-tags';
import { siteProps } from '@/kit/test/site-props';
import type { SiteSeo } from '@/types/site-pages';
import { escapeHtml, siteHead } from './server-head';

function pageWith(seo?: SiteSeo, brandName = headBrand): Page {
    const shared = siteProps('en');

    return {
        component: 'website/test',
        url: '/en',
        props: {
            ...shared,
            brand: { ...shared.brand, name: brandName },
            ...(seo ? { seo } : {}),
        },
    } as unknown as Page;
}

/** What the title callback of app.tsx adds to every title. */
const withBrand = (tags: string[]) =>
    tags.map((tag) => tag.replace('</title>', () => ` - ${headBrand}</title>`));

it.each(['full', 'bare'] as const)(
    'makes the tags that Blade prints, in the same order: %s',
    (name) => {
        const { seo, tags } = headCases[name];

        expect(readTags(withBrand(siteHead(pageWith(seo))))).toEqual(
            readTags(tags),
        );
    },
);

it('makes no tag for a page without the prop', () => {
    expect(siteHead(pageWith())).toEqual([]);
});

it('keeps the name of the brand inside its tag', () => {
    const name = `A "B" 'C' <i>&amp;`;
    const tags = readTags(siteHead(pageWith(headCases.bare.seo, name)));

    expect(tags).toHaveLength(headCases.bare.tags.length);
    expect(tags.at(-1)).toMatchObject({
        property: 'og:site_name',
        content: name,
    });
});

it('never lets structured data close its script block', () => {
    const data = '{"name":"</script><script>alert(1)</script>"}';
    const tags = readTags(
        siteHead(pageWith({ ...headCases.full.seo, structuredData: data })),
    );

    expect(tags).toHaveLength(headCases.full.tags.length);
    expect(JSON.parse(tags.at(-1)!.text!)).toEqual(JSON.parse(data));
});

it('escapes the five characters that mean something in HTML', () => {
    expect(escapeHtml(`&<>"'`)).toBe('&amp;&lt;&gt;&quot;&#39;');
});
