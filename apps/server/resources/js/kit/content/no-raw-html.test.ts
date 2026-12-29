// The raw-HTML guard of plan-WP-09 decision 39 (and step 2 F): content is structured blocks,
// printed as text nodes, so XSS is impossible by construction. This test fails the build when a
// file of the CMS renderer, the CMS pages, or any other WP-09 admin screen reaches for raw HTML:
// the React escape hatch, or a DOM write of markup. It reads every .ts and .tsx file (tests too)
// under the folders below. The forbidden words are built from parts here, so this file itself
// carries none of them.
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';

const js = resolve('resources/js');

/** Folders and files the guard reads (decision 39 names the first two; F adds the rest). */
const ROOTS = [
    'kit/content',
    'pages/admin/cms',
    'kit/settings',
    'kit/rules',
    'kit/admin',
    'kit/layouts/admin-page.tsx',
    'pages/admin',
    // The public website (plan-WP-10): what an editor wrote is printed as text there too.
    'site',
    'pages/website',
];

const FORBIDDEN = [
    ['dangerously', 'Set', 'Inner', 'HTML'].join(''),
    ['inner', 'HTML'].join(''),
    ['outer', 'HTML'].join(''),
    ['insert', 'Adjacent', 'HTML'].join(''),
    ['create', 'Contextual', 'Fragment'].join(''),
    ['document', '.write'].join(''),
];

/** The forbidden words a text uses, in order of the list. */
function rawHtmlIn(text: string): string[] {
    return FORBIDDEN.filter((word) => text.includes(word));
}

function filesUnder(path: string): string[] {
    if (!existsSync(path)) {
        return [];
    }

    if (statSync(path).isFile()) {
        return /\.(ts|tsx)$/.test(path) ? [path] : [];
    }

    return readdirSync(path).flatMap((name) => filesUnder(join(path, name)));
}

describe('raw-HTML guard (decision 39)', () => {
    it('catches a planted violation of each kind', () => {
        for (const word of FORBIDDEN) {
            expect(rawHtmlIn(`<div ${word}={x} />`)).toEqual([word]);
        }

        expect(rawHtmlIn('<p>{block.text}</p>')).toEqual([]);
    });

    it('reads the CMS renderer folder and the CMS pages', () => {
        const read = ROOTS.flatMap((root) => filesUnder(join(js, root)));

        expect(read.some((file) => file.includes(join('kit', 'content')))).toBe(
            true,
        );
    });

    it('no screen file of the admin or of the website reaches for raw HTML', () => {
        const hits = [
            ...new Set(ROOTS.flatMap((root) => filesUnder(join(js, root)))),
        ]
            .map((file) => ({
                file: relative(js, file),
                words: rawHtmlIn(readFileSync(file, 'utf8')),
            }))
            .filter((hit) => hit.words.length > 0);

        expect(hits).toEqual([]);
    });
});
