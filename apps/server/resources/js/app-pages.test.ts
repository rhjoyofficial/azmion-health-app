// The page globs of app.tsx (R11): test files next to pages never ship as pages, in the normal
// build or in the gallery build (found 13 Dec: pages/error.test.tsx was in the manifest).
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';

const app = readFileSync(resolve('resources/js/app.tsx'), 'utf8');

describe('app.tsx page globs', () => {
    it('leave test files out of the pages and of the gallery pages', () => {
        expect(app).toContain("'!./pages/**/*.test.tsx'");
        expect(app).toContain("'!./pages/dev/**/*.test.tsx'");
    });
});
