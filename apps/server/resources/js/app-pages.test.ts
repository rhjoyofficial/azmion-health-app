// The page globs of app.tsx and work-areas.ts (R11): test files next to pages never ship as pages, in the normal
// build or in the gallery build (found 13 Dec: pages/error.test.tsx was in the manifest).
import { readFileSync } from 'node:fs';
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

    it('the start knows the pages of the website, and the rest stands in work-areas.ts', () => {
        expect(read('app.tsx').match(/'\.\/pages\/[^']*'/g)).toEqual([
            "'./pages/website/*.tsx'",
            "'./pages/error.tsx'",
        ]);
        expect(read('work-areas.ts')).toContain("'!./pages/website/**'");
    });
});
