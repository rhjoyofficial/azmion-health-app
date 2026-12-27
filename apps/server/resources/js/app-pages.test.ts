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

    it('the list of the other areas holds the pages the server names, all of them and nothing else', () => {
        // The first list of the file; the second is for the gallery build only.
        const [, globs] = read('work-areas.ts').match(
            /glob<PageModule>\(\[([^\]]*)\]/,
        )!;
        const named = (sign: RegExp) =>
            [...globs!.matchAll(/'(!?)([^']+)'/g)]
                .filter(([, not]) => sign.test(not!))
                .flatMap(([, , glob]) =>
                    globSync(glob!, { cwd: resolve('resources/js') }),
                )
                .map((file) => file.replaceAll('\\', '/').replace(/^\.\//, ''))
                .filter((file) => file.endsWith('.tsx'))
                .map((file) => file.replace(/^pages\//, '').slice(0, -4));
        const out = new Set(named(/^!$/));
        const every = named(/^$/);
        const list = every.filter((name) => !out.has(name));

        const server = globSync('{app,routes}/**/*.php')
            .map((file) => readFileSync(file, 'utf8'))
            .join('');
        // The sign-in steps get their area from the address (Foundation\Http\AuthPages).
        const STEPS =
            /^(?:admin|console|patient)\/auth\/(?:sign-in|second-step|set-pin)$/;
        const byServer = (name: string) =>
            STEPS.test(name) || server.includes(`'${name}'`);

        // A part of a page stands in parts/, cards/ or tabs/, or by its name in work-areas.ts.
        expect(list.filter((name) => !byServer(name))).toEqual([]);
        expect(
            every.filter(
                (name) =>
                    byServer(name) &&
                    !list.includes(name) &&
                    !/^website\/|^error$|^dev\/ui-kit/.test(name),
            ),
        ).toEqual([]);
        expect(list.length).toBeGreaterThan(80);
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
