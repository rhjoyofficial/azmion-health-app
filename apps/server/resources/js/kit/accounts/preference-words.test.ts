// The display choices of patients (PA-86) and of staff (DC-62, AD) are the same switches, so they read one set of words
// (`accounts.preferences.*`). `accounts.staff_prefs.*` holds only what is said to staff alone: a word that stands in both
// sets would be changed in one of them some day.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, it } from 'vite-plus/test';

it.each(['en', 'bn'])(
    'has one set of words for the display choices, %s',
    (locale) => {
        const words = JSON.parse(
            readFileSync(
                join(process.cwd(), 'lang/json/accounts', `${locale}.json`),
                'utf8',
            ),
        ) as Record<string, string>;
        const shared = Object.entries(words)
            .filter(([key]) => key.startsWith('accounts.preferences.'))
            .map(([, text]) => text);
        const repeated = Object.entries(words)
            .filter(
                ([key, text]) =>
                    key.startsWith('accounts.staff_prefs.') &&
                    shared.includes(text),
            )
            .map(([key]) => key);

        expect(shared.length).toBeGreaterThan(0);
        expect(repeated).toEqual([]);
    },
);
