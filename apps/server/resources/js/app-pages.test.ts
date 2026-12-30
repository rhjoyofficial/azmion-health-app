// The page globs of app.tsx and of the lists of the areas, areas/*.ts (R11): test files next to pages never ship as pages, in the normal
// build or in the gallery build (found 13 Dec: pages/error.test.tsx was in the manifest).
import { globSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';
import { wordSurfaceOf } from '@/kit/i18n/surfaces';
import { workPage } from '@/work-areas';

const read = (name: string) =>
    readFileSync(resolve('resources/js', name), 'utf8');

/** The areas with a list of their own. A new file in areas/ is read here without another line. */
const AREAS = globSync('*.ts', { cwd: resolve('resources/js/areas') }).map(
    (file) => file.slice(0, -3),
);
const listFile = (area: string) => read(`areas/${area}.ts`);

const pagesUnder = (glob: string, folder: string) =>
    globSync(glob, { cwd: resolve('resources/js', folder) })
        .map((file) => file.replaceAll('\\', '/').replace(/^.*?pages\//, ''))
        .filter((file) => file.endsWith('.tsx'))
        .map((file) => file.slice(0, -4));

/** The pages in the list of an area: the first list of its file; the second one of dev.ts is for the gallery build only. */
function pagesOf(area: string): string[] {
    const [, globs] = listFile(area).match(/glob<PageModule>\(\[([^\]]*)\]/)!;
    const named = (sign: string) =>
        [...globs!.matchAll(/'(!?)([^']+)'/g)]
            .filter(([, not]) => not === sign)
            .flatMap(([, , glob]) => pagesUnder(glob!, 'areas'));
    const out = new Set(named('!'));

    return named('').filter((name) => !out.has(name));
}

describe('page globs', () => {
    it('leave test files out of the pages and of the gallery pages', () => {
        expect(read('app.tsx')).toContain("'!./pages/**/*.test.tsx'");
        for (const area of AREAS.filter((name) => name !== 'dev')) {
            expect(listFile(area), area).toContain("'!../pages/**/*.test.tsx'");
        }
        // Both lists of dev.ts, also the one of the gallery.
        expect(
            listFile('dev').split("'!../pages/dev/**/*.test.tsx'").length - 1,
        ).toBe(2);
    });

    it('the lists of the other areas hold the pages the server names, all of them and nothing else', () => {
        const every = pagesUnder('./pages/**/*.tsx', '.');
        const list = AREAS.flatMap(pagesOf);

        const server = globSync('{app,routes}/**/*.php')
            .map((file) => readFileSync(file, 'utf8'))
            .join('');
        // The sign-in steps get their area from the address (Foundation\Http\AuthPages).
        const STEPS =
            /^(?:admin|console|patient)\/auth\/(?:sign-in|second-step|set-pin)$/;
        const byServer = (name: string) =>
            STEPS.test(name) || server.includes(`'${name}'`);

        // A part of a page stands in parts/, cards/ or tabs/, or by its name in the list of its area.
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
        const own = words.replace('../../', '../../../');
        expect(listFile('dev').split(own).length - 1).toBe(2);
        // The lists of the areas name their word files by the area, once to load them and once for the retry.
        for (const area of AREAS.filter((name) => name !== 'dev')) {
            expect(
                listFile(area).split(`/json/{${area}.words}/*.json'`).length -
                    1,
                area,
            ).toBe(2);
        }
    });

    it('each page stands in the list of its own area, in exactly one, and is found there', async () => {
        expect(AREAS.toSorted()).toEqual([
            'admin',
            'console',
            'dev',
            'patient',
        ]);
        const areaOf = (name: string) => {
            const [area] = wordSurfaceOf(name).split('_');

            return area === 'all' ? 'dev' : area;
        };
        for (const area of AREAS) {
            const wrong = pagesOf(area).filter((name) => areaOf(name) !== area);
            expect(wrong, area).toEqual([]);
        }

        const list = AREAS.flatMap(pagesOf);
        expect(list.length).toBe(new Set(list).size);
        const lost = await Promise.all(
            list.map(async (name) =>
                typeof (await workPage(name)) === 'function' ? [] : [name],
            ),
        );
        expect(lost.flat()).toEqual([]);
        expect(await workPage('admin/no-such-page')).toBeUndefined();
        expect(await workPage('admin/home.test')).toBeUndefined();
    });

    it('the start knows the pages of the website, and the rest stands in the lists of the areas', () => {
        expect(read('app.tsx').match(/'\.\/pages\/[^']*'/g)).toEqual([
            "'./pages/website/*.tsx'",
            "'./pages/error.tsx'",
        ]);
        expect(
            AREAS.flatMap(pagesOf).filter((name) =>
                /^website\/|^error$/.test(name),
            ),
        ).toEqual([]);
        // The file every signed-in page loads names no page: those stand in the list of the area.
        expect(read('work-areas.ts')).not.toContain('./pages/**');
    });
});
