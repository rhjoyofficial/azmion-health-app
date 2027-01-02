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

it('the words write Latin digits: the setting of the reader alone makes others of a number', () => {
    // The button that shows what the other digits look like, and the receipts: a Bangla paper has Bangla digits throughout.
    const isSample = (key: string) =>
        key === 'accounts.preferences.digits_bangla' ||
        key.startsWith('papers.');
    const other = readdirSync(langRoot).flatMap((name) =>
        ['bn', 'en'].flatMap((locale) =>
            Object.entries(
                JSON.parse(
                    readFileSync(
                        resolve(langRoot, name, `${locale}.json`),
                        'utf8',
                    ),
                ) as Record<string, string>,
            )
                .filter(
                    ([key, text]) =>
                        /[\u09E6-\u09EF]/.test(text) && !isSample(key),
                )
                .map(([key]) => key),
        ),
    );

    expect(other).toEqual([]);
});
