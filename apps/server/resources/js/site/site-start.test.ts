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
    [/^kit\/(?!media\/)(\w+\/)?index\.ts$/, 'a whole folder of the kit'],
    [/^pages\/(admin|console|patient|dev)\//, 'page of a work area'],
    [/^routes\/app\/|^actions\//, 'addresses of the patient web'],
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

it('the player comes with the page of one video only', () => {
    const carry = pages.filter((page) =>
        startedBy(page).has('kit/media/video-player.tsx'),
    );

    expect(carry).toEqual(['website/video']);
});
