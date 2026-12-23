// Words by surface (plan-WP-10, lead decision K5): a page of the public website loads the word files of the
// website only; every other page loads them all. Read from the source, not from a few pages: for each
// page file every module it reaches is read, and a word of a file its surface does not load fails.
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';
import { loadMessages } from './messages';
import { SITE_WORDS, wordSurfaceOf } from './surfaces';

const jsRoot = resolve('resources/js');
const langRoot = resolve('lang/json');
// `accounts_deletion` is never sent to a page: words the server sends to staff as text (CR-28).
const namespaces = readdirSync(langRoot).filter(
    (name) => name !== 'accounts_deletion',
);
const never = [
    ...namespaces.filter((name) => name.startsWith('admin_')),
    'settings_catalogue',
    'permissions',
    'dev',
];

const IMPORT =
    /(?:^|\n)\s*(?:import|export)\s+(type\s)?[^'"`;]*?from\s*['"]([^'"]+)['"]|import\(\s*['"]([^'"]+)['"]|(?:^|\n)import\s*['"]([^'"]+)['"]/g;
// A key starts with the name of its file, also where the rest is filled in: `auth_errors.${code}`.
const WORD = new RegExp(`['"\`](${namespaces.join('|')})\\.[a-z0-9_$]`, 'g');

function fileOf(from: string, target: string): string | undefined {
    if (!/^(@\/|\.)/.test(target)) {
        return undefined;
    }

    const base = target.startsWith('@/')
        ? join(jsRoot, target.slice(2))
        : resolve(dirname(from), target);

    return ['.ts', '.tsx', '/index.ts', '/index.tsx', '']
        .map((end) => base + end)
        .find((path) => /\.tsx?$/.test(path) && existsSync(path));
}

const readFile = new Map<string, { words: string[]; imports: string[] }>();

function look(file: string) {
    const known = readFile.get(file);

    if (known) {
        return known;
    }

    const text = readFileSync(file, 'utf8');
    const found = {
        words: [...new Set([...text.matchAll(WORD)].map((match) => match[1]!))],
        // `import type` is gone after the build.
        imports: [...text.matchAll(IMPORT)]
            .filter((match) => match[1] === undefined)
            .map((match) => fileOf(file, match[2] ?? match[3] ?? match[4]!))
            .filter((path) => path !== undefined),
    };
    readFile.set(file, found);

    return found;
}

/** `name of the word file (module that uses it)` for everything the page and KitRoot reach. */
function wordsOf(page: string): { name: string; file: string }[] {
    const seen = new Set<string>();
    const next = [
        join(jsRoot, 'pages', `${page}.tsx`),
        join(jsRoot, 'kit/theme/kit-root.tsx'),
    ];

    while (next.length > 0) {
        const file = next.pop()!;

        if (!seen.has(file)) {
            seen.add(file);
            next.push(...look(file).imports);
        }
    }

    return [...seen].flatMap((file) =>
        look(file).words.map((name) => ({
            name,
            file: relative(jsRoot, file),
        })),
    );
}

const missing = (page: string, loaded: readonly string[]) =>
    wordsOf(page)
        .filter(({ name }) => !loaded.includes(name))
        .map(({ name, file }) => `${name} (${file})`);

const pages = readdirSync(join(jsRoot, 'pages'), { recursive: true })
    .map((path) => String(path).replaceAll('\\', '/'))
    .filter((path) => path.endsWith('.tsx') && !path.includes('.test.'))
    .map((path) => path.replace(/\.tsx$/, ''));
const sitePages = pages.filter((page) => wordSurfaceOf(page) === 'site');
const otherPages = pages.filter((page) => wordSurfaceOf(page) === 'all');

describe('each page finds its words', () => {
    it('the scan sees the pages, and a page that would miss words', () => {
        expect(sitePages).toContain('website/home');
        expect(otherPages).toEqual(
            expect.arrayContaining([
                'error',
                'website/freeze',
                'patient/home',
                'console/home',
                'admin/home',
                'dev/ui-kit',
            ]),
        );
        expect(missing('admin/home', SITE_WORDS).join()).toContain(
            'admin_nav (',
        );
        expect(missing('website/freeze', SITE_WORDS)).toContain(
            `auth (${join('pages', 'website', 'freeze.tsx')})`,
        );
    });

    it.each(sitePages)('%s: every word is in a file of the website', (page) => {
        expect(missing(page, SITE_WORDS)).toEqual([]);
    });

    it.each(otherPages)('%s: every word is in a file that is there', (page) => {
        expect(missing(page, namespaces)).toEqual([]);
    });
});

describe.each(['bn', 'en'] as const)('what is loaded, %s', (locale) => {
    const keysOf = (names: readonly string[]) =>
        names
            .flatMap((name) =>
                Object.keys(
                    JSON.parse(
                        readFileSync(
                            join(langRoot, name, `${locale}.json`),
                            'utf8',
                        ),
                    ) as Record<string, string>,
                ),
            )
            .sort();

    it('the website: its own files, whole, and no staff word', async () => {
        const words = Object.keys(await loadMessages(locale, 'site')).sort();

        expect(words).toEqual(keysOf(SITE_WORDS));
        expect(
            words.filter((key) => never.includes(key.split('.')[0]!)),
        ).toEqual([]);
    });

    it('every other page: every word file, whole', async () => {
        const words = Object.keys(await loadMessages(locale, 'all')).sort();

        expect(words).toEqual(keysOf(namespaces));
    });
});
