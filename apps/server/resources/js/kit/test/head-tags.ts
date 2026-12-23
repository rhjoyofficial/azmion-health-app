// The head of a website page in the tests. fixtures/site-head.json holds two pages with the tags Blade prints
// for them; SiteFrameTest compares it with views/site/head.blade.php, the tests here with the browser half
// (site/server-head.ts). A tag that only one half knows fails on one of the two sides.
import type { SiteSeo } from '@/types/site-pages';
import fixture from './fixtures/site-head.json';

export const headBrand = fixture.brand;
export const headCases = fixture.cases as Record<
    'full' | 'bare',
    { seo: SiteSeo; tags: string[] }
>;

/** A tag as the browser understands it: how a value is escaped and the order of attributes do not count. */
function read(element: Element) {
    return {
        tag: element.localName,
        text: element.textContent,
        ...Object.fromEntries(
            element
                .getAttributeNames()
                .map((name) => [name, element.getAttribute(name)]),
        ),
    };
}

/** The elements that each text makes, all of them: a value that breaks out of its tag shows as one more. */
export function readTags(html: string[]) {
    return html.flatMap((text) => {
        const template = document.createElement('template');
        template.innerHTML = text;

        return [...template.content.children].map(read);
    });
}

/** The tags of the document that Inertia keeps, without the title, which a page may name itself. */
export function managedTags() {
    return [...document.head.querySelectorAll('[data-inertia]:not(title)')].map(
        read,
    );
}
