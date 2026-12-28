// The fonts of the papers we print are the ones of the pages (plan-WP-13 decision 36). The server keeps copies, because its image has no
// node_modules; when a font package is updated, this test names the file to copy again.
import { readFileSync, readdirSync } from 'node:fs';
import { expect, it } from 'vite-plus/test';

const HIND = 'node_modules/@fontsource/hind-siliguri/files/hind-siliguri';
const FROM: Record<string, string> = {
    'hind-siliguri-bengali-400.woff2': `${HIND}-bengali-400-normal.woff2`,
    'hind-siliguri-bengali-700.woff2': `${HIND}-bengali-700-normal.woff2`,
    'hind-siliguri-latin-400.woff2': `${HIND}-latin-400-normal.woff2`,
    'hind-siliguri-latin-700.woff2': `${HIND}-latin-700-normal.woff2`,
    'inter-latin.woff2':
        'node_modules/@fontsource-variable/inter/files/inter-latin-wght-normal.woff2',
};
const FOLDER = 'resources/documents/fonts';

it('prints with the fonts of the pages', () => {
    expect(
        readdirSync(FOLDER).filter((name) => name.endsWith('.woff2')),
    ).toEqual(Object.keys(FROM).sort());

    for (const [copy, original] of Object.entries(FROM)) {
        expect(
            readFileSync(`${FOLDER}/${copy}`).equals(readFileSync(original)),
            copy,
        ).toBe(true);
    }
});
