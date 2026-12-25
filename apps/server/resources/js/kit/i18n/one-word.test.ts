// One word for one thing: a consult is পরামর্শ on every page (decided 25 Dec 2026). The frames of the design
// say কনসাল্ট in the menu; sdlc/0001-health-app-build/evidence/wp-12/figma.md holds the difference.
import { readFileSync, readdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { expect, it } from 'vite-plus/test';

const langRoot = resolve('lang/json');

it('a consult is called by one word in Bangla', () => {
    const other = readdirSync(langRoot).flatMap((name) =>
        Object.entries(
            JSON.parse(
                readFileSync(resolve(langRoot, name, 'bn.json'), 'utf8'),
            ) as Record<string, string>,
        )
            .filter(([, text]) => text.includes('কনসাল্ট'))
            .map(([key]) => key),
    );

    expect(other).toEqual([]);
});
