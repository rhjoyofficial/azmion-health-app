// Every page name of plan-WP-10 has a page, so that the server's tests find their components.
import { existsSync } from 'node:fs';
import { resolve } from 'node:path';
import { expect, it } from 'vite-plus/test';

const PAGES = [
    'home',
    'services',
    'faq',
    'blog',
    'post',
    'legal-index',
    'legal-page',
    'legal-consent',
    'cms-page',
    'doctors',
    'doctor',
    'error',
];

it.each(PAGES)('%s has a page file', (name) => {
    expect(existsSync(resolve(`resources/js/pages/website/${name}.tsx`))).toBe(
        true,
    );
});
