// The browser half of the head of a website page (plan-WP-10 decision 11). Blade prints the tags on the first
// load (views/site/head.blade.php); Inertia calls this for every page it opens, puts the tags in by their
// data-inertia mark and removes the ones the new page does not have. Change both halves together:
// kit/test/fixtures/site-head.json holds them equal. Inertia takes HTML, so every value is escaped here.
import type { Page } from '@inertiajs/core';
import type { SiteSeo } from '@/types/site-pages';
import type { BrandProp } from '@/types/ui-kit';

const ENTITIES: Record<string, string> = {
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;',
};

export const escapeHtml = (value: string): string =>
    value.replace(/[&<>"']/g, (character) => ENTITIES[character]!);

function tag(name: string, key: string, values: Record<string, string>) {
    const attributes = Object.entries({ ...values, 'data-inertia': key }).map(
        ([attribute, value]) => ` ${attribute}="${escapeHtml(value)}"`,
    );

    return `<${name}${attributes.join('')}>`;
}

const meta = (name: string, content: string) =>
    tag('meta', name, { name, content });
const openGraph = (property: string, content: string) =>
    tag('meta', property, { property, content });

/** The option `serverHead` of createInertiaApp. A page without the prop `seo` has none of these tags. */
export function siteHead(page: Page): string[] {
    const seo = page.props.seo as SiteSeo | undefined;
    const brand = page.props.brand as BrandProp;

    if (!seo) {
        return [];
    }

    return [
        // Without the brand: the title callback of app.tsx adds it.
        `${tag('title', 'title', {})}${escapeHtml(seo.title)}</title>`,
        meta('description', seo.description),
        meta('robots', seo.robots),
        ...(seo.canonical === null
            ? []
            : [
                  tag('link', 'canonical', {
                      rel: 'canonical',
                      href: seo.canonical,
                  }),
                  openGraph('og:url', seo.canonical),
              ]),
        ...seo.alternates.map(({ locale, href }) =>
            tag('link', `alternate-${locale}`, {
                rel: 'alternate',
                hreflang: locale,
                href,
            }),
        ),
        openGraph('og:title', seo.title),
        openGraph('og:description', seo.description),
        openGraph('og:type', seo.ogType),
        openGraph('og:image', seo.ogImage),
        openGraph('og:site_name', brand.name),
        // Text of a script is not HTML: "<" is written the way JSON allows, so it cannot close the block.
        ...(seo.structuredData === null
            ? []
            : [
                  `${tag('script', 'ld', { type: 'application/ld+json' })}${seo.structuredData.replaceAll('<', '\\u003C')}</script>`,
              ]),
    ];
}
