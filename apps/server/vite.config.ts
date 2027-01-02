import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { parseEnv } from 'node:util';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig, lazyPlugins } from 'vite-plus';
import type { Plugin } from 'vite-plus';
import { playwright } from 'vite-plus/test/browser-playwright';
import { browserCommands } from './resources/js/kit/test/browser-commands';
import { wordFilesOfArea } from './resources/js/kit/i18n/surfaces';
import { answersOfOurServer } from './resources/js/kit/test/browser-server';

// WAYFINDER_COMMAND (environment, or the git-ignored apps/server/.env) overrides how Wayfinder
// calls artisan. A second worktree sets it, because the running `app` container mounts the MAIN
// checkout and would generate the main routes (plan-WP-06, "How tests run").
function wayfinderOverride(): string | undefined {
    if (process.env.WAYFINDER_COMMAND) {
        return process.env.WAYFINDER_COMMAND;
    }

    try {
        return parseEnv(readFileSync('.env', 'utf8')).WAYFINDER_COMMAND;
    } catch {
        return undefined;
    }
}

// D-21: on Windows, PHP runs only inside Docker, so Wayfinder calls artisan in the
// running `app` container. On Linux (CI, or inside a container) PHP is local.
const wayfinderCommand =
    wayfinderOverride() ??
    (process.platform === 'win32'
        ? 'docker compose -f ../../infra/local/compose.yaml exec -T app php artisan wayfinder:generate'
        : 'php artisan wayfinder:generate');

// Which modules travel together (Rolldown's `output.codeSplitting`). Left to itself the build makes one file per set
// of pages that share something, and a first view of the website asked for 36 small files, most of them after a
// wait of a whole round on a phone. A group takes what its test names WITH everything that needs, less what a
// group above it has. Names of our own files, so a name that is gone shows as a page that grows:
// kit/test/site-weight.browser.test.tsx holds the size and the number of files.
const ours = (names: string) =>
    new RegExp(
        `[\\\\/]resources[\\\\/]js[\\\\/](?:${names.replaceAll('/', '[\\\\/]')})\\.tsx?$`,
    );
/** The icons a page of the website shows; site/site-start.test.ts holds the list. */
const siteIcons = JSON.parse(
    readFileSync('resources/js/site/site-icons.json', 'utf8'),
) as string[];
const chunkGroups = [
    // React, Inertia, the root of every page, and the icons of the website, which every page wants a handful of.
    {
        name: 'start',
        test: new RegExp(
            `${ours('kit/theme/kit-root').source}|[\\\\/]lucide-react[\\\\/]dist[\\\\/]esm[\\\\/]icons[\\\\/](?:${siteIcons.join('|')})\\.js$`,
        ),
        priority: 50,
    },
    // The other icons: 0.2 kB each, and with every work package they grow.
    {
        name: 'icons',
        test: /[\\/]lucide-react[\\/]dist[\\/]esm[\\/]icons[\\/]/,
        minShareCount: 2,
        priority: 40,
    },
    // What stands in the frame of every area: the sheet, the button, the banners, the top bar with its switches, the frame of the
    // pages before the sign-in, which is the one of the website, with the number 999 in its footer. Whatever a signed-in
    // page shares with the website belongs here, like the row that opens and closes: from the group "site" it would bring the
    // whole website along (page-weight test). And the 0.2 kB that measure a mark to tick: without them here a box to tick would bring what
    // places a window.
    {
        name: 'frame',
        test: new RegExp(
            `${ours('components/ui/sheet|hooks/use-mobile|kit/actions/button|kit/display/(?:badge|disclosure)|kit/feedback/state-block|kit/layouts/(?:slots|website-layout)|kit/navigation/(?:bars|website-top-bar)').source}|[\\\\/]@radix-ui[\\\\/]react-use-size[\\\\/]`,
        ),
        priority: 30,
    },
    // What places a window beside its button: the menu of an account, a tooltip, the calendar. The frame of a signed-in page fetches it
    // after the first look (kit/navigation/later.ts), so it stands apart from what moves through a group with the arrow keys (page-weight test).
    {
        name: 'floating',
        test: /[\\/]@radix-ui[\\/]react-popper[\\/]/,
        priority: 28,
    },
    // What every form has, and what reads a phone number or a date: 5 kB. The small forms of the website need no more than this.
    {
        name: 'inputs',
        test: ours(
            'kit/forms/(?:form-field|text-input|select|parse|parsed-field)',
        ),
        priority: 25,
    },
    // One choice of a few, and what moves through a group with the arrow keys, which menus and tabs take from here: the first page of the
    // staff has a choice, and no other field.
    {
        name: 'choice',
        test: new RegExp(
            `${ours('kit/forms/radio-group').source}|[\\\\/]@radix-ui[\\\\/]react-roving-focus[\\\\/]`,
        ),
        priority: 22,
    },
    // The larger fields, with the calendar: 9 kB, for the filter of the doctors and the forms of a login.
    {
        name: 'fields',
        test: ours('kit/forms/(?:money-input|date-input)'),
        priority: 20,
    },
    // The website: its frame and the parts its pages are made of. Not what our people write in blocks (content-blocks.tsx): five pages
    // show that, and it comes with them.
    {
        name: 'site',
        test: ours(
            'site/(?:site-shell|content-page|section|more-link|site-photo|post-card|question-list|emergency-strip|doctor-strip|list-focus|language-label)',
        ),
        priority: 10,
    },
    // The cover of a video goes alone, above the cards: the pages of the staff show covers too, and must not get the website with them.
    {
        name: 'video-cover',
        test: ours('kit/media/cover'),
        priority: 9,
    },
    // The card of a video and the list beside a player: the website and the patient area both show them, and left alone each became a
    // small file of its own.
    {
        name: 'video-cards',
        test: ours('site/(?:video-card|video-more)'),
        priority: 8,
    },
];

/**
 * kit/i18n/site-words.json is the one list of the word files of the website (the server reads it too), kit/i18n/surfaces.ts that of
 * the other areas, and a glob takes only text that stands in the file: the names are written into it here.
 */
const wordFilesInGlobs = (): Plugin => ({
    name: 'word-files-in-globs',
    enforce: 'pre',
    transform(code, id) {
        if (
            !/\/(?:kit\/i18n\/messages|areas\/\w+)\.ts$/.test(id.split('?')[0]!)
        ) {
            return null;
        }

        const names = JSON.parse(
            readFileSync('resources/js/kit/i18n/site-words.json', 'utf8'),
        ) as string[];

        return {
            code: code
                .replaceAll(
                    'json/{site-words.json}/',
                    `json/{${names.join(',')}}/`,
                )
                .replace(
                    /json\/\{(\w+)\.words\}\//g,
                    (_, area: string) =>
                        `json/{${wordFilesOfArea(area).join(',')}}/`,
                ),
            map: null,
        };
    },
});

// Component tests (vp test) need React only: no Laravel, Inertia page glob or Wayfinder run.
const testing = process.env.VITEST !== undefined;

export default defineConfig({
    plugins: lazyPlugins(() =>
        testing
            ? [wordFilesInGlobs(), react({ compiler: true })]
            : [
                  laravel({
                      input: [
                          'resources/css/app.css',
                          // The website alone; app.blade.php gives each page its one.
                          'resources/css/site.css',
                          'resources/js/app.tsx',
                      ],
                      refresh: true,
                  }),
                  wordFilesInGlobs(),
                  inertia(),
                  react({ compiler: true }),
                  tailwindcss(),
                  wayfinder({
                      formVariants: true,
                      command: wayfinderCommand,
                  }),
              ],
    ),
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
    build: {
        rolldownOptions: { output: { codeSplitting: { groups: chunkGroups } } },
    },
    // Two projects: `unit` (jsdom, `pnpm test`) and `browser` (headless Chromium through
    // Playwright, `pnpm test:browser`, plan-WP-06 R16): real layout, so axe runs with the contrast
    // rule on, keys go through the browser, screenshots and page weight are real.
    test: {
        projects: [
            {
                extends: true,
                test: {
                    name: 'unit',
                    environment: 'jsdom',
                    include: ['resources/js/**/*.test.{ts,tsx}'],
                    exclude: ['resources/js/**/*.browser.test.{ts,tsx}'],
                    setupFiles: ['resources/js/kit/test/setup.ts'],
                    restoreMocks: true,
                },
            },
            {
                extends: true,
                plugins: [tailwindcss(), answersOfOurServer()],
                // Pre-bundle every package the browser tests import before the first test runs: a
                // package found late re-bundles and breaks the files already loading (fresh CI).
                optimizeDeps: {
                    entries: [
                        'resources/js/**/*.browser.test.{ts,tsx}',
                        'resources/js/kit/test/browser-setup.ts',
                    ],
                    // Named here because the look above misses them: a test only plays the first (vi.mock), and only a
                    // worker imports the second (kit/content/pdf-reader.ts).
                    include: [
                        '@laravel/echo-react',
                        'pdfjs-dist/legacy/build/pdf.worker.min.mjs',
                    ],
                    // Look at every run. Vite keeps the last bundle while its config and the lock file stay
                    // the same, so a folder with an older bundle would miss what a new test imports.
                    force: true,
                },
                test: {
                    name: 'browser',
                    include: ['resources/js/**/*.browser.test.{ts,tsx}'],
                    setupFiles: ['resources/js/kit/test/browser-setup.ts'],
                    globalSetup: [
                        'resources/js/kit/test/browser-global-setup.ts',
                    ],
                    restoreMocks: true,
                    // One file at a time: the screenshots and the viewport belong to one page.
                    fileParallelism: false,
                    testTimeout: 60_000,
                    browser: {
                        enabled: true,
                        provider: playwright(),
                        headless: true,
                        screenshotFailures: false,
                        instances: [{ browser: 'chromium' }],
                        viewport: { width: 1280, height: 900 },
                        commands: browserCommands,
                    },
                },
            },
        ],
    },
    server: {
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/vendor/**',
            ],
        },
    },
    lint: {
        ignorePatterns: [
            'vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'tailwind.config.js',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
        ],
        // jsx-a11y on (plan-WP-06 decision 32) and no dangerouslySetInnerHTML (R24), besides
        // oxlint's default plugins.
        plugins: ['react', 'unicorn', 'typescript', 'oxc', 'jsx-a11y'],
        rules: {
            'react/no-danger': 'error',
            // Custom-styled controls (Radix parts, the progress bar, status regions) need roles;
            // the native tags cannot carry the Figma look.
            'jsx-a11y/prefer-tag-over-role': 'off',
        },
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            'composer.json',
            'resources/js/components/ui/*',
            'resources/views/mail/*',
            // Spec yardsticks: written by scripts/spec-*.py and compared byte for byte by their --check step.
            'tests/Schema/*.json',
            // The copy of services/ai/openapi.yaml, compared byte for byte by scripts/ai-contract.py --check.
            'tests/Fixtures/AI/openapi.yaml',
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
