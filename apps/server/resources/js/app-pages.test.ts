// The page globs of app.tsx and work-areas.ts (R11): test files next to pages never ship as pages, in the normal
// build or in the gallery build (found 13 Dec: pages/error.test.tsx was in the manifest).
import { globSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';

const read = (name: string) =>
    readFileSync(resolve('resources/js', name), 'utf8');

describe('page globs', () => {
    it('leave test files out of the pages and of the gallery pages', () => {
        expect(read('app.tsx')).toContain("'!./pages/**/*.test.tsx'");
        expect(read('work-areas.ts')).toContain("'!./pages/**/*.test.tsx'");
        expect(read('work-areas.ts')).toContain("'!./pages/dev/**/*.test.tsx'");
    });

    it('the parts of a page are not in the list of pages, and no page the server names is one of them', () => {
        const parts = [
            './pages/**/parts.tsx',
            './pages/**/parts/**',
            './pages/**/cards/**',
            './pages/**/tabs/**',
        ];
        const list = read('work-areas.ts');
        expect(parts.filter((glob) => !list.includes(`'!${glob}'`))).toEqual(
            [],
        );

        const names = parts
            .flatMap((glob) => globSync(glob, { cwd: resolve('resources/js') }))
            .map((file) => file.replaceAll('\\', '/'))
            .filter((file) => file.endsWith('.tsx') && !file.includes('.test.'))
            .map((file) => file.replace(/^(\.\/)?pages\//, '').slice(0, -4));
        const server = globSync('{app,routes}/**/*.php')
            .map((file) => readFileSync(file, 'utf8'))
            .join('');
        expect(names.length).toBeGreaterThan(20);
        expect(names.filter((name) => server.includes(`'${name}'`))).toEqual(
            [],
        );
    });

    it('the words of the website stand in one list, also for the other areas', () => {
        const words = "'!../../lang/json/{site-words.json}/*.json'";
        expect(read('work-areas.ts').split(words).length - 1).toBe(2);
    });

    it('the start knows the pages of the website, and the rest stands in work-areas.ts', () => {
        expect(read('app.tsx').match(/'\.\/pages\/[^']*'/g)).toEqual([
            "'./pages/website/*.tsx'",
            "'./pages/error.tsx'",
        ]);
        expect(read('work-areas.ts')).toContain("'!./pages/website/**'");
    });
});
