// Owner decision (verifier rounds 3 and 4): the kit, the pages and layouts that use it, and every
// file the kit imports paint only with semantic theme tokens (`bg-surface-*`, `text-text-*`,
// `border-border-*` ...), never a raw palette step (`bg-warning-50`, `hover:bg-primary-700`,
// `text-white`), a raw colour value or a palette variable. A raw step does not change in Night,
// which is how a notice ended up with white text on a pale surface (1.09:1).
//
// What it reads: app.tsx (it wraps every page in KitRoot and the shared layouts), every .ts/.tsx
// file under resources/js/kit, every page or layout that imports the kit, and every file those
// import (followed through `@/` and relative imports).
// What it catches: palette steps on every colour utility (bg, text, border and its sides, ring,
// inset-ring, ring-offset, fill, stroke, outline, divide, gradient stops, decoration, placeholder,
// caret, accent, shadow, inset-shadow, drop-shadow, text-shadow), white and black, the Tailwind 4
// variable shorthand `bg-(--palette-var)`, bracket values (`bg-[#fff]`, `bg-[white]`,
// `bg-[rgb(...)]`, `bg-[color-mix(...)]`), arbitrary properties (`[--x:#fff]`), `var(--x, #fff)`
// fallbacks, palette variables, inline style colours and SVG fill/stroke values in TSX. The
// palette names are read from the installed Tailwind theme and from tokens.css, not typed here.
// Known limit: a class string built at runtime (`bg-${tone}-50`) is not seen; build class maps
// from whole literal class names, as the kit does.
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';

const js = resolve('resources/js');

const tailwindTheme = readFileSync(
    resolve('node_modules/tailwindcss/theme.css'),
    'utf8',
);
const tokensCss = readFileSync(resolve('resources/css/tokens.css'), 'utf8');

const paletteNames = [
    ...new Set(
        [
            ...tailwindTheme.matchAll(/--color-([a-z]+)-\d{2,3}\s*:/g),
            ...tokensCss.matchAll(/--color-([a-z]+)-\d{2,3}\s*:/g),
        ].map((match) => match[1]!),
    ),
].sort((a, b) => a.localeCompare(b));

/** CSS named colours (CSS Color 4), without transparent and currentcolor. */
const NAMED =
    'aliceblue|antiquewhite|aqua|aquamarine|azure|beige|bisque|black|blanchedalmond|blue|blueviolet|brown|burlywood|cadetblue|chartreuse|chocolate|coral|cornflowerblue|cornsilk|crimson|cyan|darkblue|darkcyan|darkgoldenrod|darkgray|darkgreen|darkgrey|darkkhaki|darkmagenta|darkolivegreen|darkorange|darkorchid|darkred|darksalmon|darkseagreen|darkslateblue|darkslategray|darkslategrey|darkturquoise|darkviolet|deeppink|deepskyblue|dimgray|dimgrey|dodgerblue|firebrick|floralwhite|forestgreen|fuchsia|gainsboro|ghostwhite|gold|goldenrod|gray|green|greenyellow|grey|honeydew|hotpink|indianred|indigo|ivory|khaki|lavender|lavenderblush|lawngreen|lemonchiffon|lightblue|lightcoral|lightcyan|lightgoldenrodyellow|lightgray|lightgreen|lightgrey|lightpink|lightsalmon|lightseagreen|lightskyblue|lightslategray|lightslategrey|lightsteelblue|lightyellow|lime|limegreen|linen|magenta|maroon|mediumaquamarine|mediumblue|mediumorchid|mediumpurple|mediumseagreen|mediumslateblue|mediumspringgreen|mediumturquoise|mediumvioletred|midnightblue|mintcream|mistyrose|moccasin|navajowhite|navy|oldlace|olive|olivedrab|orange|orangered|orchid|palegoldenrod|palegreen|paleturquoise|palevioletred|papayawhip|peachpuff|peru|pink|plum|powderblue|purple|rebeccapurple|red|rosybrown|royalblue|saddlebrown|salmon|sandybrown|seagreen|seashell|sienna|silver|skyblue|slateblue|slategray|slategrey|snow|springgreen|steelblue|tan|teal|thistle|tomato|turquoise|violet|wheat|white|whitesmoke|yellow|yellowgreen';

const PALETTE = paletteNames.join('|');
const FUNC = '(?:rgba?|hsla?|oklch|oklab|lab|lch|hwb|color-mix|color)\\(';
/** A raw colour value: hex, a colour function or a named colour. */
const VALUE = `(?:#[0-9a-fA-F]{3,8}|${FUNC}|(?:${NAMED})(?![\\w-]))`;
const PROPERTY =
    'bg|text|border(?:-[trblxyse])?|inset-ring|ring(?:-offset)?|fill|stroke|outline|divide|from|via|to|decoration|placeholder|caret|accent|inset-shadow|drop-shadow|text-shadow|shadow';
const PALETTE_VAR = `--(?:color-|dorodi-)?(?:${PALETTE}|white|black)(?:-\\d{2,3})?`;

const RAW = new RegExp(
    [
        // a palette step, white or black
        `(?<![\\w-])(?:${PROPERTY})-(?:(?:${PALETTE})-\\d{2,3}|white|black)(?:\\/\\d+)?(?![\\w-])`,
        // Tailwind 4 variable shorthand naming a palette variable
        `(?<![\\w-])(?:${PROPERTY})-\\((?:color:)?${PALETTE_VAR}\\)`,
        // a bracket value that is a colour
        `(?<![\\w-])(?:${PROPERTY})-\\[(?:color:)?${VALUE}`,
        // an arbitrary property with a colour value
        `\\[[\\w-]+:${VALUE}`,
        // a palette variable, or any variable with a colour fallback
        `var\\(\\s*--(?:color-|dorodi-)(?:${PALETTE}|white|black)(?:-\\d{2,3})?\\s*\\)`,
        `var\\(\\s*--[\\w-]+\\s*,\\s*${VALUE}`,
        // inline style colours
        `\\b(?:color|background|backgroundColor|borderColor|border(?:Top|Right|Bottom|Left)Color|outlineColor|caretColor|accentColor|textDecorationColor|fill|stroke|stopColor|boxShadow|textShadow)\\s*:\\s*['"\`]\\s*${VALUE}`,
        // SVG paint attributes
        `\\b(?:fill|stroke|stop-color|stopColor|flood-color|floodColor|lighting-color)\\s*=\\s*\\{?\\s*['"\`]\\s*${VALUE}`,
    ].join('|'),
    'g',
);

function walk(dir: string): string[] {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);

        return statSync(path).isDirectory() ? walk(path) : [path];
    });
}

const isSource = (path: string) =>
    /\.(ts|tsx)$/.test(path) && !/\.test\.(ts|tsx)$/.test(path);

function resolveImport(from: string, spec: string): string | null {
    const base = spec.startsWith('@/')
        ? join(js, spec.slice(2))
        : spec.startsWith('.')
          ? resolve(dirname(from), spec)
          : null;

    if (!base) {
        return null;
    }

    for (const candidate of [
        base,
        `${base}.tsx`,
        `${base}.ts`,
        join(base, 'index.tsx'),
        join(base, 'index.ts'),
    ]) {
        if (
            existsSync(candidate) &&
            statSync(candidate).isFile() &&
            isSource(candidate)
        ) {
            return candidate;
        }
    }

    return null;
}

/** The kit, the pages and layouts that use it, and everything they import. */
function scannedFiles(): string[] {
    const roots = [
        // app.tsx puts every page inside KitRoot and the shared layouts.
        join(js, 'app.tsx'),
        ...walk(join(js, 'kit')).filter(
            (path) => isSource(path) && !path.includes(join('kit', 'test')),
        ),
        // resources/js/layouts left with the starter shell (plan-WP-09 decision 47); read it again if it comes back.
        ...['pages', 'layouts']
            .filter((dir) => existsSync(join(js, dir)))
            .flatMap((dir) =>
                walk(join(js, dir)).filter(
                    (path) =>
                        isSource(path) &&
                        readFileSync(path, 'utf8').includes('@/kit/'),
                ),
            ),
    ];
    const seen = new Set<string>();
    const queue = [...roots];

    while (queue.length > 0) {
        const file = queue.pop()!;

        if (seen.has(file)) {
            continue;
        }

        seen.add(file);
        const source = readFileSync(file, 'utf8');

        for (const match of source.matchAll(
            /(?:from\s+|import\s*\(\s*|import\s+)['"]([^'"]+)['"]/g,
        )) {
            const target = resolveImport(file, match[1]!);

            if (target && !seen.has(target)) {
                queue.push(target);
            }
        }
    }

    return [...seen].sort();
}

/** Each exception names the file, the exact match and why it must stay. */
const EXCEPTIONS: { file: string; match: string; reason: string }[] = [];

function findings(): string[] {
    return scannedFiles().flatMap((file) => {
        const name = relative(js, file).replaceAll('\\', '/');

        return readFileSync(file, 'utf8')
            .split('\n')
            .flatMap((line, index) =>
                [...line.matchAll(RAW)]
                    .map((match) => match[0])
                    .filter(
                        (match) =>
                            !EXCEPTIONS.some(
                                (exception) =>
                                    name === exception.file &&
                                    exception.match === match,
                            ),
                    )
                    .map((match) => `${name}:${index + 1} ${match}`),
            );
    });
}

const caught = (text: string) => [...text.matchAll(RAW)].length > 0;

describe('raw colours', () => {
    it('reads the palette names from Tailwind and the tokens', () => {
        for (const name of ['red', 'zinc', 'neutral', 'mauve', 'taupe']) {
            expect(paletteNames).toContain(name);
        }

        for (const name of ['primary', 'warning', 'ink', 'night', 'line']) {
            expect(paletteNames).toContain(name);
        }
    });

    it('reads the kit, its pages and layouts, and every file they import', () => {
        const files = scannedFiles().map((file) =>
            relative(js, file).replaceAll('\\', '/'),
        );

        expect(files).toContain('kit/theme/kit-root.tsx');
        expect(files).toContain('pages/error.tsx');
        // Imported by the kit, not inside it.
        expect(files).toContain('components/ui/sheet.tsx');
        // components/user-info.tsx left with the starter shell (plan-WP-09 decision 47).
        expect(files.some((file) => file.includes('kit/test/'))).toBe(false);
    });

    it('catches what it must (the rule itself)', () => {
        for (const raw of [
            'bg-warning-50',
            'hover:bg-primary-700',
            'dark:text-ai-100',
            'text-white',
            'border-t-night-700',
            'bg-zinc-900/50',
            'bg-black/80',
            'bg-mauve-200',
            'inset-shadow-red-500',
            'drop-shadow-black',
            'inset-ring-sky-300',
            'text-shadow-blue-400',
            'bg-(--color-red-500)',
            'bg-(color:--dorodi-warning-50)',
            'bg-[#fff4e5]',
            'bg-[white]',
            'text-[rgb(0,0,0)]',
            'bg-[color-mix(in_srgb,red,blue)]',
            'fill-[oklch(0.5_0.1_20)]',
            '[--x:#fff]',
            '[background-color:hotpink]',
            '[--tooltip-bg:var(--color-night-900)]',
            'bg-(--x) var(--surface, #fff)',
            "style={{ color: '#ffffff' }}",
            "style={{ backgroundColor: 'white' }}",
            '<path fill="#0E7C74" />',
            "<circle stroke={'red'} />",
        ]) {
            expect(caught(raw), raw).toBe(true);
        }

        for (const fine of [
            'bg-surface-warning-subtle',
            'text-text-primary',
            'border-border-default',
            'bg-(--surface-card)',
            '[--tooltip-bg:var(--color-surface-inverse-deep)]',
            'var(--surface-card)',
            'text-h2',
            'fill="none"',
            'stroke="currentColor"',
            'bg-transparent',
            'text-tan-label',
        ]) {
            expect(caught(fine), fine).toBe(false);
        }
    });

    // Reads every one of those files: about 3 seconds alone, more than the usual 5 on a busy PC.
    it('finds none in the kit, its pages and layouts, and what they import', () => {
        expect(findings()).toEqual([]);
    }, 30_000);
});
