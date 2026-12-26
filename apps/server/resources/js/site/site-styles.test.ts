// The website has a stylesheet of its own, css/site.css (NFR-03): only the utilities of the files its pages can load. A file
// missing from its list would lose its look without an error, and a file of another area would bring back the weight. So
// the list is held against the files themselves: app.tsx and every page of the website, followed through every import,
// those that load later (`import()`) too.
import { existsSync, globSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { expect, it, vi } from 'vite-plus/test';

// Reads about a hundred files: slow on a full PC, not on a free one (as in site-start.test.ts).
vi.setConfig({ testTimeout: 20_000 });

const cssRoot = resolve('resources/css');
const jsRoot = resolve('resources/js');
const css = readFileSync(join(cssRoot, 'site.css'), 'utf8');
const nameOf = (file: string) => relative(jsRoot, file).replaceAll('\\', '/');

const IMPORT =
    /(?:^|\n)\s*(?:import|export)\s+(?!type\b)(?:[^'";]*?\sfrom\s+)?'([^']+)'|\bimport\(\s*'([^']+)'/g;
/** Made by the build from the routes: addresses, never a class. */
const ADDRESSES = /^(routes|wayfinder|actions)\//;

function filesOfTheWebsite(): string[] {
    const found = new Set<string>();
    const next = [
        join(jsRoot, 'app.tsx'),
        ...readdirSync(join(jsRoot, 'pages/website'))
            .filter((name) => name.endsWith('.tsx') && !name.includes('.test.'))
            .map((name) => join(jsRoot, 'pages/website', name)),
    ];

    while (next.length > 0) {
        const file = next.pop()!;

        if (found.has(file)) {
            continue;
        }

        found.add(file);
        for (const [, still, later] of readFileSync(file, 'utf8').matchAll(
            IMPORT,
        )) {
            const target = (still ?? later)!;

            if (!/^(@\/|\.)/.test(target) || target.endsWith('.json')) {
                continue;
            }

            const base = target.startsWith('@/')
                ? join(jsRoot, target.slice(2))
                : resolve(dirname(file), target);
            const path = ['.ts', '.tsx', '/index.ts', '/index.tsx']
                .map((end) => base + end)
                .find(existsSync);

            if (path === undefined && !ADDRESSES.test(nameOf(base))) {
                throw new Error(`${nameOf(file)} imports ${target}, not found`);
            }
            if (path !== undefined) {
                next.push(path);
            }
        }
    }

    return [...found].map(nameOf).filter((name) => !ADDRESSES.test(name));
}

const listed = [...css.matchAll(/^@source '([^']+)';$/gm)].flatMap(
    ([, pattern]) =>
        globSync(pattern!, { cwd: cssRoot }).map((file) =>
            nameOf(resolve(cssRoot, file)),
        ),
);

it('looks for classes in every file the website can load, and in no other', () => {
    const used = filesOfTheWebsite();

    expect(used).toEqual(
        expect.arrayContaining([
            'site/site-shell.tsx',
            'components/ui/sheet.tsx',
            'kit/feedback/toast.tsx',
        ]),
    );
    expect(used.filter((name) => !listed.includes(name))).toEqual([]);
    expect(listed.filter((name) => !used.includes(name))).toEqual([]);
});

it('takes the rest from app.css and searches nowhere by itself', () => {
    expect(css.match(/^@import .*$/gm)).toEqual([
        "@import './app.css' source(none);",
    ]);
    expect(css).not.toMatch(/@theme|@layer|@utility/);
});
