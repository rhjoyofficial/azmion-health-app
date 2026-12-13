// Owner decision (verifier round 3): the kit, and the pages and layouts that use it, paint only
// with semantic theme tokens (`bg-surface-*`, `text-text-*`, `border-border-*` ...), never a raw
// palette step (`bg-warning-50`, `text-ink-500`, `hover:bg-primary-700`, `text-white`), a raw hex
// value or a palette variable. A raw step does not change in Night, which is how a notice ended up
// with white text on a pale surface (1.09:1).
import { describe, expect, it } from 'vite-plus/test';

const sources = import.meta.glob<string>(
    [
        '../**/*.{ts,tsx}',
        '../../pages/**/*.tsx',
        '../../layouts/**/*.tsx',
        '!../**/*.test.{ts,tsx}',
        '!../../pages/**/*.test.tsx',
        '!../../layouts/**/*.test.tsx',
        '!../test/**',
    ],
    { query: '?raw', import: 'default', eager: true },
);

const PALETTE =
    'primary|ai|perk|danger|warning|success|info|ink|line|bg|night|slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose';
const PROPERTY =
    'bg|text|border(?:-[trblxyse])?|ring(?:-offset)?|fill|stroke|outline|divide|from|via|to|decoration|placeholder|caret|accent|shadow';

/** Raw colour utilities: a palette step, white or black, or an arbitrary colour value. */
const RAW = new RegExp(
    [
        `(?<![\\w-])(?:${PROPERTY})-(?:(?:${PALETTE})-\\d{2,3}|white|black)(?:\\/\\d+)?(?![\\w-])`,
        `(?<![\\w-])(?:${PROPERTY})-\\[(?:#|rgb|hsl|oklch)[^\\]]*\\]`,
        `var\\(--(?:color-|dorodi-)(?:${PALETTE}|white|black)(?:-\\d{2,3})?\\)`,
    ].join('|'),
    'g',
);

/**
 * Files outside the kit are checked only when they use it (the starter kit's own pages are
 * replaced in later WPs). Each exception names the file, the class and why it must stay.
 */
const EXCEPTIONS: { file: string; match: string; reason: string }[] = [];

function usesKit(path: string, source: string): boolean {
    return path.startsWith('../') && !path.startsWith('../../')
        ? true
        : source.includes('@/kit/');
}

function findings(): string[] {
    return Object.entries(sources).flatMap(([path, source]) =>
        usesKit(path, source)
            ? source.split('\n').flatMap((line, index) =>
                  [...line.matchAll(RAW)]
                      .map((match) => match[0])
                      .filter(
                          (match) =>
                              !EXCEPTIONS.some(
                                  (exception) =>
                                      path.endsWith(exception.file) &&
                                      exception.match === match,
                              ),
                      )
                      .map((match) => `${path}:${index + 1} ${match}`),
              )
            : [],
    );
}

describe('raw colours', () => {
    it('reads the kit, its pages and layouts (the glob is not empty)', () => {
        const paths = Object.keys(sources);

        expect(paths.some((path) => path.endsWith('kit-root.tsx'))).toBe(true);
        expect(paths.some((path) => path.endsWith('pages/error.tsx'))).toBe(
            true,
        );
    });

    it('catches what it must (the rule itself)', () => {
        const caught = (text: string) => [...text.matchAll(RAW)].length > 0;

        expect(caught('bg-warning-50')).toBe(true);
        expect(caught('hover:bg-primary-700')).toBe(true);
        expect(caught('dark:text-ai-100')).toBe(true);
        expect(caught('text-white')).toBe(true);
        expect(caught('border-t-night-700')).toBe(true);
        expect(caught('bg-zinc-900/50')).toBe(true);
        expect(caught('bg-[#fff4e5]')).toBe(true);
        expect(caught('[--tooltip-bg:var(--color-night-900)]')).toBe(true);
        expect(caught('bg-surface-warning-subtle')).toBe(false);
        expect(caught('text-text-primary')).toBe(false);
        expect(caught('border-border-default')).toBe(false);
        expect(caught('text-h2')).toBe(false);
    });

    it('finds none in the kit, its pages and layouts', () => {
        expect(findings()).toEqual([]);
    });
});
