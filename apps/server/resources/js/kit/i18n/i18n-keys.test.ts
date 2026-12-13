// Translation files (plan-WP-06 decisions 14, 15, R24): every namespace has bn and en with the
// same keys, no empty value, no em dash, no HTML; every literal t('...') key in resources/js exists.
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';

const langRoot = join(process.cwd(), 'lang/json');
const jsRoot = join(process.cwd(), 'resources/js');

type Messages = Record<string, string>;

const namespaces = readdirSync(langRoot, { withFileTypes: true })
    .filter((entry) => entry.isDirectory())
    .map((entry) => entry.name);

function read(namespace: string, locale: string): Messages {
    return JSON.parse(
        readFileSync(join(langRoot, namespace, `${locale}.json`), 'utf8'),
    ) as Messages;
}

function sourceFiles(dir: string): string[] {
    return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const path = join(dir, entry.name);

        if (entry.isDirectory()) {
            return ['actions', 'routes', 'wayfinder'].includes(entry.name)
                ? []
                : sourceFiles(path);
        }

        return /\.tsx?$/.test(entry.name) && !/\.test\.tsx?$/.test(entry.name)
            ? [path]
            : [];
    });
}

describe('translation files', () => {
    it('has the common namespace', () => {
        expect(namespaces).toContain('common');
    });

    it.each(namespaces)(
        '%s: bn and en hold the same keys, prefixed with the namespace',
        (namespace) => {
            const bn = read(namespace, 'bn');
            const en = read(namespace, 'en');

            expect(Object.keys(bn).sort()).toEqual(Object.keys(en).sort());

            for (const key of Object.keys(en)) {
                expect(key.startsWith(`${namespace}.`), key).toBe(true);
            }
        },
    );

    it.each(namespaces)(
        '%s: no empty value, no em dash, no HTML tag',
        (namespace) => {
            for (const locale of ['bn', 'en']) {
                for (const [key, value] of Object.entries(
                    read(namespace, locale),
                )) {
                    expect(
                        typeof value === 'string' && value.trim() !== '',
                        `${locale} ${key}`,
                    ).toBe(true);
                    expect(
                        value.includes('\u2014'),
                        `${locale} ${key} em dash`,
                    ).toBe(false);
                    expect(
                        /<\/?[a-z][^>]*>/i.test(value),
                        `${locale} ${key} html`,
                    ).toBe(false);
                }
            }
        },
    );

    it('has every literal t() key used in resources/js, in both languages', () => {
        const all: Record<string, Messages> = { bn: {}, en: {} };

        for (const namespace of namespaces) {
            Object.assign(all.bn, read(namespace, 'bn'));
            Object.assign(all.en, read(namespace, 'en'));
        }

        const missing: string[] = [];

        for (const file of sourceFiles(jsRoot)) {
            const text = readFileSync(file, 'utf8');

            for (const match of text.matchAll(
                /\bt\(\s*['"]([a-z][\w.-]*)['"]/g,
            )) {
                const key = match[1];

                for (const locale of ['bn', 'en'] as const) {
                    if (
                        !(key in all[locale]) &&
                        !(`${key}.other` in all[locale])
                    ) {
                        missing.push(
                            `${locale} ${key} (${file.slice(jsRoot.length + 1)})`,
                        );
                    }
                }
            }
        }

        expect(missing).toEqual([]);
    });
});
