import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { parseEnv } from 'node:util';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig, lazyPlugins } from 'vite-plus';
import { playwright } from 'vite-plus/test/browser-playwright';
import { browserCommands } from './resources/js/kit/test/browser-commands';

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

// Component tests (vp test) need React only: no Laravel, Inertia page glob or Wayfinder run.
const testing = process.env.VITEST !== undefined;

export default defineConfig({
    plugins: lazyPlugins(() =>
        testing
            ? [react({ compiler: true })]
            : [
                  laravel({
                      input: ['resources/css/app.css', 'resources/js/app.tsx'],
                      refresh: true,
                  }),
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
                plugins: [tailwindcss()],
                // Pre-bundle every package the browser tests import before the first test runs: a
                // package found late re-bundles and breaks the files already loading (fresh CI).
                optimizeDeps: {
                    entries: [
                        'resources/js/**/*.browser.test.{ts,tsx}',
                        'resources/js/kit/test/browser-setup.ts',
                    ],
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
        overrides: [
            {
                // Starter sign-in pages and two-factor parts: WP-07 replaces them (plan-WP-06,
                // "Not touched"). The QR code is server-made SVG from Fortify.
                files: [
                    'resources/js/pages/auth/**',
                    'resources/js/components/passkey-register.tsx',
                    'resources/js/components/two-factor-setup-modal.tsx',
                ],
                rules: {
                    'jsx-a11y/no-autofocus': 'off',
                    'jsx-a11y/tabindex-no-positive': 'off',
                    'react/no-danger': 'off',
                },
            },
        ],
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
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
