// What a page of the website starts (NFR-03): app.tsx with KitRoot, and the page, followed from file to file through
// the imports the browser loads at once. A phone on a slow line pays for every one of them, so what belongs to a
// work area, or is only for a moment (a call, a toast, a report), may not stand there. An `import()` is loaded
// when it is asked for and is not followed. The packed size has its own ceiling: kit/test/site-weight.browser.test.tsx.
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { describe, expect, it, vi } from 'vite-plus/test';
import { wordSurfaceOf } from '@/kit/i18n/surfaces';

// Each case reads every file a page starts. All cases together take under a second on a free machine, but one took 7.3 s
// on a full PC: over the usual 5 s, which says something about the disk and nothing about the page.
vi.setConfig({ testTimeout: 20_000 });

const jsRoot = resolve('resources/js');
const slashes = (path: string) => path.replaceAll('\\', '/');
const nameOf = (file: string) => slashes(relative(jsRoot, file));

const IMPORT =
    /(?:^|\n)\s*(?:import|export)\s+(type\s)?[^'"`;]*?from\s*['"]([^'"]+)['"]|(?:^|\n)import\s*['"]([^'"]+)['"]/g;

function fileOf(from: string, target: string): string {
    const base = target.startsWith('@/')
        ? join(jsRoot, target.slice(2))
        : resolve(dirname(from), target);
    const file = ['.ts', '.tsx', '/index.ts', '/index.tsx', '']
        .map((end) => base + end)
        .find((path) => /\.[a-z]+$/.test(path) && existsSync(path));

    if (file === undefined) {
        throw new Error(`${nameOf(from)} imports ${target}, not found`);
    }

    return file;
}

/** Everything a page starts (our files by name, packages by theirs), each with the file that asks for it. */
function startedBy(page: string): Map<string, string> {
    const found = new Map<string, string>();
    const next = [
        join(jsRoot, 'app.tsx'),
        join(jsRoot, 'pages', `${page}.tsx`),
    ];
    next.forEach((file) => found.set(nameOf(file), 'the page itself'));

    while (next.length > 0) {
        const file = next.pop()!;

        if (!/\.tsx?$/.test(file)) {
            continue;
        }
        for (const [, type, from, bare] of readFileSync(file, 'utf8').matchAll(
            IMPORT,
        )) {
            const target = (from ?? bare)!;

            if (type !== undefined) {
                continue;
            }

            const own = /^(@\/|\.)/.test(target);
            const path = own ? fileOf(file, target) : target;
            const name = own ? nameOf(path) : target;

            if (!found.has(name)) {
                found.set(name, nameOf(file));
                if (own) {
                    next.push(path);
                }
            }
        }
    }

    return found;
}

/** Never in the start of a page of the website, and why. */
const NEVER: readonly [RegExp, string][] = [
    [
        /^(@laravel\/echo-react|laravel-echo|pusher-js|lib\/echo\.ts)$/,
        'live connection',
    ],
    [/^livekit|\/livekit/, 'video call'],
    [/^pdfjs-dist/, 'PDF reader'],
    [
        /^sonner$|^kit\/feedback\/toast\.tsx$/,
        'toast: kit/feedback/toast-region.tsx loads it',
    ],
    [/^@radix-ui\/react-tooltip$/, 'tooltip'],
    [/^input-otp$/, 'code field'],
    [/^kit\/(admin|console|doctors|auth|accounts|roster)\//, 'work area'],
    [
        /^kit\/navigation\/(sidebar|top-bars|admin-nav|account|index)\.tsx?$/,
        'frame of a work area',
    ],
    [/^kit\/layouts\/(admin|work-area)/, 'frame of a work area'],
    [
        /^kit\/(layouts\/page-state|navigation\/acting-for-bar)\.tsx$/,
        'no page of the website shows it',
    ],
    [/^kit\/(?!media\/)(\w+\/)?index\.ts$/, 'a whole folder of the kit'],
    [/^pages\/(admin|console|patient|dev)\//, 'page of a work area'],
    [/^routes\/app\/|^actions\//, 'addresses of the patient web'],
    [
        /^kit\/feedback\/emergency\.tsx$/,
        'the blocks around 999; the number alone is kit/feedback/emergency-number.ts',
    ],
    [/^work-areas\.ts$/, 'the pages and words of the other areas'],
    [/^kit\/i18n\/surfaces\.ts$/, 'the lists of the word files of every area'],
];

const pages = readdirSync(join(jsRoot, 'pages/website'))
    .filter((name) => name.endsWith('.tsx') && !name.includes('.test.'))
    .map((name) => `website/${name.slice(0, -4)}`)
    // Two pages wear the frame of the website and belong to an account.
    .filter((page) => wordSurfaceOf(page) === 'site');

it('sees every page of the website, and follows the imports to their end', () => {
    expect(pages).toEqual(
        expect.arrayContaining(['website/home', 'website/doctors']),
    );
    expect([...startedBy('website/home').keys()]).toEqual(
        expect.arrayContaining([
            '@inertiajs/react',
            'kit/theme/kit-root.tsx',
            'site/site-shell.tsx',
            'kit/navigation/website-top-bar.tsx',
            'components/ui/sheet.tsx',
            '@radix-ui/react-dialog',
        ]),
    );
});

describe.each(pages)('%s', (page) => {
    it('starts nothing that belongs to a work area or only to a moment', () => {
        const wrong = [...startedBy(page)].flatMap(([name, from]) =>
            NEVER.filter(([pattern]) => pattern.test(name)).map(
                ([, why]) => `${name} (${why}), asked for by ${from}`,
            ),
        );

        expect(wrong).toEqual([]);
    });
});

const NUMBER = 'kit/feedback/emergency-number.ts';

const ourFiles = (folder: string): string[] =>
    readdirSync(folder, { withFileTypes: true }).flatMap((entry) =>
        entry.isDirectory()
            ? ourFiles(join(folder, entry.name))
            : [join(folder, entry.name)],
    );

it('999 comes with the first script: the number stands in one file, and nothing loads that file later', () => {
    const sources = ourFiles(jsRoot).filter(
        (file) =>
            /\.tsx?$/.test(file) &&
            !/\.test\.tsx?$/.test(file) &&
            !/^(kit\/test|actions|routes)\//.test(nameOf(file)),
    );
    const holding = (text: RegExp) =>
        sources
            .filter((file) => text.test(readFileSync(file, 'utf8')))
            .map(nameOf);

    expect(holding(/['"`]tel:999/)).toEqual([NUMBER]);
    expect(holding(/import\(\s*'[^']*feedback\/emergency[^']*'\s*\)/)).toEqual(
        [],
    );
    // The footer and the strip of every page of the website call it.
    expect(pages.filter((page) => !startedBy(page).has(NUMBER))).toEqual([]);
});

/** The file of an icon by its name: lucide has several names for one icon. */
function iconFiles(): Map<string, string> {
    const list = readFileSync(
        resolve('node_modules/lucide-react/dist/esm/lucide-react.js'),
        'utf8',
    );
    const files = new Map<string, string>();
    for (const [, names, file] of list.matchAll(
        /export \{([^}]*)\} from '\.\/icons\/([a-z0-9-]+)\.js'/g,
    )) {
        for (const [, name] of names!.matchAll(/default as (\w+)/g)) {
            files.set(name!, file!);
        }
    }

    return files;
}

it('the icons of the website travel with the start of every page (site/site-icons.json, vite.config.ts)', () => {
    const files = iconFiles();
    const used = new Set<string>();
    for (const page of pages) {
        for (const name of [
            ...startedBy(page).keys(),
            'kit/feedback/toast.tsx',
        ]) {
            const path = join(jsRoot, name);
            if (!existsSync(path) || !/\.tsx?$/.test(path)) {
                continue;
            }
            for (const [, names] of readFileSync(path, 'utf8').matchAll(
                /import \{([^}]*)\} from ['"]lucide-react['"]/g,
            )) {
                names!
                    .split(',')
                    .map((name) => name.trim().split(' as ')[0]!)
                    .filter((name) => name !== '' && !name.startsWith('type '))
                    .forEach((name) => used.add(files.get(name) ?? `?${name}`));
            }
        }
    }

    expect(
        JSON.parse(readFileSync(join(jsRoot, 'site/site-icons.json'), 'utf8')),
    ).toEqual([...used].sort());
});

it('the player comes with the page of one video only', () => {
    const carry = pages.filter((page) =>
        startedBy(page).has('kit/media/video-player.tsx'),
    );

    expect(carry).toEqual(['website/video']);
});
