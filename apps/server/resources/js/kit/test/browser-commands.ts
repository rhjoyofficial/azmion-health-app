// Commands of `pnpm test:browser` (plan-WP-06 R16). They run in the Vitest Node process, never in
// the page: the test asks, Node reads the build or writes an evidence file. Every path is fixed
// here; the page sends only a checked file name or font file names that are matched, never
// opened as paths.
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { gzipSync } from 'node:zlib';
import type { BrowserCommand } from 'vite-plus/test/node';
import { surfaceLoads, wordSurfaceOf } from '../i18n/surfaces';

const here = dirname(fileURLToPath(import.meta.url));
const serverRoot = resolve(here, '../../../..');

/** The gallery build the page-weight test measures (browser-global-setup.ts makes it). */
export const pageWeightBuildDir = join(
    serverRoot,
    'node_modules/.cache/dorodi-page-weight',
);

/** Screenshots and the page-weight record land with the proof of their work package. */
const evidenceRoot = resolve(
    serverRoot,
    '../../sdlc/0001-health-app-build/evidence',
);

/** The WP-06 proof folder (the default of `writeEvidence`). */
export const evidenceDir = join(evidenceRoot, 'wp-06');

/**
 * The work packages whose browser tests write evidence (WP-07: the sign-in screenshot rounds;
 * WP-09: the admin screenshot rounds; WP-18: the vault pages).
 */
const EVIDENCE_FOLDERS = [
    'wp-06',
    'wp-07',
    'wp-09',
    'wp-10',
    'wp-18',
    'wp-23',
] as const;

type EvidenceFolder = (typeof EVIDENCE_FOLDERS)[number];

/**
 * A normal run (the gate, CI) writes its shots and records here, outside git, so it never
 * dirties the tree (verifier round 2, LOW 4). `KIT_RECORD_EVIDENCE=1 pnpm test:browser`
 * refreshes the committed evidence on purpose.
 */
export const scratchEvidenceDir = join(
    serverRoot,
    'node_modules/.cache/dorodi-evidence',
);

const recording = process.env.KIT_RECORD_EVIDENCE === '1';

// Upper case for the Figma frame codes of WP-07 and WP-09 (WB-14-1440-bn.png, AD-32-1440-en.png).
const EVIDENCE_NAME = /^[A-Za-z0-9][A-Za-z0-9-]*\.(png|json)$/;
const FONT_NAME = /^[a-z0-9-]+\.woff2$/;

type ManifestChunk = {
    file: string;
    css?: string[];
    imports?: string[];
    isEntry?: boolean;
};

type Weight = { files: number; raw: number; gzip: number };

function weigh(paths: string[], gzip: boolean): Weight {
    return paths.reduce<Weight>(
        (total, path) => {
            const bytes = readFileSync(path);

            return {
                files: total.files + 1,
                raw: total.raw + bytes.length,
                gzip:
                    total.gzip +
                    (gzip ? gzipSync(bytes, { level: 9 }) : bytes).length,
            };
        },
        { files: 0, raw: 0, gzip: 0 },
    );
}

/**
 * Saves a screenshot (base64 PNG from `page.screenshot`) or a JSON record as evidence, in the
 * folder of its work package (WP-06 unless named; a scratch run keeps WP-06 at the top).
 */
const writeEvidence: BrowserCommand<
    [
        name: string,
        content: string,
        encoding: 'base64' | 'utf8',
        folder?: EvidenceFolder,
    ]
> = (_context, name, content, encoding, folder = 'wp-06') => {
    if (!EVIDENCE_NAME.test(name)) {
        throw new Error(`Refused evidence file name: ${name}`);
    }

    if (!EVIDENCE_FOLDERS.includes(folder)) {
        throw new Error(`Refused evidence folder: ${String(folder)}`);
    }

    const sub = folder === 'wp-06' ? '' : folder;
    const dir = recording
        ? join(evidenceRoot, folder)
        : join(scratchEvidenceDir, sub);
    mkdirSync(dir, { recursive: true });
    writeFileSync(join(dir, name), Buffer.from(content, encoding));

    return recording
        ? `sdlc/0001-health-app-build/evidence/${folder}/${name}`
        : `node_modules/.cache/dorodi-evidence/${sub === '' ? '' : `${sub}/`}${name}`;
};

/**
 * Bytes of one page view in the production gallery build: the entry script with every chunk it
 * imports, the page chunk with its imports, the CSS of all of them, the word files the app loads for
 * the area of the page (kit/i18n/surfaces.ts), and the font files the browser really fetched (names
 * from the page). HTML is the server's and is not part of this count.
 * `wordsOf`: a gallery page that stands for a page of an area names that page, and the words of that
 * area are weighed; without it the words are those of the page itself, all of them for the gallery.
 */
/**
 * A text each of these keeps in a built file. The imports of our files are followed in site/site-start.test.ts; this
 * sees what the build put into the same file (the chunk groups of vite.config.ts).
 */
const NEVER_STARTED: Readonly<Record<string, string>> = {
    'pusher-js': 'pusher:',
    'livekit-client': 'livekit',
    'pdfjs-dist': 'GlobalWorkerOptions',
    sonner: 'data-sonner-toaster',
    'admin kit': 'admin_nav.home',
    'React for developers': 'Rules of Hooks',
    'pages of the other areas': './pages/patient/',
    'words of the other areas': 'lang/json/admin_settings/',
    'icons of the other areas': 'FolderHeart',
    'the blocks around 999': 'feedback.emergency.other_language',
};

function marksIn(files: readonly string[]): string[] {
    const text = files.map((file) => readFileSync(file, 'utf8')).join('\n');

    return Object.keys(NEVER_STARTED).filter((name) =>
        text.includes(NEVER_STARTED[name]!),
    );
}

const pageWeight: BrowserCommand<
    [page: string, locale: 'bn' | 'en', fonts: string[], wordsOf?: string]
> = (_context, page, locale, fonts, wordsOf = page) => {
    const manifest = JSON.parse(
        readFileSync(join(pageWeightBuildDir, 'manifest.json'), 'utf8'),
    ) as Record<string, ManifestChunk>;
    const pageKey = `resources/js/pages/${page}.tsx`;

    if (!manifest[pageKey]) {
        throw new Error(`The gallery build has no page ${pageKey}`);
    }

    const js = new Set<string>();
    const css = new Set<string>();
    const visit = (key: string) => {
        const chunk = manifest[key];

        if (!chunk || js.has(chunk.file)) {
            return;
        }

        js.add(chunk.file);
        chunk.css?.forEach((file) => css.add(file));
        chunk.imports?.forEach(visit);
    };

    visit('resources/js/app.tsx');
    visit(pageKey);
    // The page of another area needs the list of the pages and words of its area as well (views/app.blade.php names both files).
    if (wordSurfaceOf(wordsOf) !== 'site') {
        visit('resources/js/work-areas.ts');
        const [area] = wordSurfaceOf(wordsOf).split('_');
        const list = `resources/js/areas/${area === 'all' ? 'dev' : area}.ts`;

        if (!manifest[list]) {
            throw new Error(`The gallery build has no list ${list}`);
        }

        visit(list);
    }
    // What starts with the page, before its words: the script a phone reads before anything shows (NFR-03).
    const started = [...js];
    // From the folders, not from the manifest: a word file the build lost must fail, not weigh nothing.
    const words = readdirSync(join(serverRoot, 'lang/json')).filter(
        (name) =>
            name !== 'accounts_deletion' &&
            surfaceLoads(wordSurfaceOf(wordsOf), name),
    );
    words.forEach((name) => {
        const key = `lang/json/${name}/${locale}.json`;

        if (!manifest[key]) {
            throw new Error(`The gallery build has no word file ${key}`);
        }

        visit(key);
    });
    // The website has a stylesheet of its own (views/app.blade.php); a gallery page is weighed as the page it stands for.
    const styles = wordsOf.startsWith('website/') ? 'site' : 'app';
    css.add(manifest[`resources/css/${styles}.css`]!.file);

    const assets = readdirSync(join(pageWeightBuildDir, 'assets'));
    const fontFiles = fonts.map((font) => {
        if (!FONT_NAME.test(font)) {
            throw new Error(`Refused font name: ${font}`);
        }

        const stem = font.replace(/\.woff2$/, '');
        const built = assets.find(
            (file) => file.startsWith(`${stem}-`) && file.endsWith('.woff2'),
        );

        if (!built) {
            throw new Error(`No built file for the font ${font}`);
        }

        return `assets/${built}`;
    });
    const at = (files: Iterable<string>) =>
        [...files].map((file) => join(pageWeightBuildDir, file));

    const result = {
        page,
        locale,
        words,
        js: weigh(at(js), true),
        start: {
            ...weigh(at(started), true),
            // Without the mark of the build: "assets/site-3sG8DrD9.js" is "site".
            names: started.map((file) =>
                file.replace(/^.*\/|-[\w-]{8}\.js$/g, ''),
            ),
            holds: marksIn(at(started)),
        },
        css: weigh(at(css), true),
        fonts: { ...weigh(at(fontFiles), false), names: fonts },
    };

    return {
        ...result,
        total: {
            raw: result.js.raw + result.css.raw + result.fonts.raw,
            transfer: result.js.gzip + result.css.gzip + result.fonts.gzip,
        },
    };
};

/** "Reduce motion" of the phone or the PC, for every page of this browser until it is taken back. */
const reduceMotion: BrowserCommand<[isOn: boolean]> = async (context, isOn) => {
    // Playwright's page. Its types sit in a module pnpm keeps out of reach (as in browser-setup.ts).
    const { page } = context as unknown as {
        page: {
            emulateMedia: (media: {
                reducedMotion: 'reduce' | 'no-preference';
            }) => Promise<void>;
        };
    };

    await page.emulateMedia({
        reducedMotion: isOn ? 'reduce' : 'no-preference',
    });
};

export const browserCommands = { writeEvidence, pageWeight, reduceMotion };
