// The call server's own code weighs more than a whole page (plan-WP-16, step 1): only the pages of a call may bring it, and
// also those only after the press on "join". Read from the source: every module each page reaches.
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';

const root = resolve('resources/js');
const slashes = (path: string) => path.replaceAll('\\', '/');
const nameOf = (file: string) => slashes(relative(root, file));
const sources = readdirSync(root, { recursive: true })
    .map((path) => slashes(String(path)))
    .filter((path) => /\.tsx?$/.test(path) && !path.includes('.test.'));

/** What arrives together with a file; `import type` is gone after the build. */
const TOGETHER =
    /(?:^|\n)\s*(?:import|export)\s+(?!type\s)(?:[^'"`;]*?from\s*)?['"]([^'"]+)['"]/g;
/** What is fetched later. */
const LATER = /import\(\s*['"]([^'"]+)['"]/g;

function fileOf(from: string, target: string): string | undefined {
    if (!/^(@\/|\.)/.test(target)) {
        return undefined;
    }
    const base = target.startsWith('@/')
        ? join(root, target.slice(2))
        : resolve(dirname(from), target);

    return ['.ts', '.tsx', '/index.ts', '/index.tsx', '']
        .map((end) => base + end)
        .find((path) => /\.tsx?$/.test(path) && existsSync(path));
}

/** Every file is read once: more than eighty pages reach the same ones. */
const known = new Map<string, string[]>();

function filesOfKind(file: string, kind: RegExp): string[] {
    const key = `${kind.source} ${file}`;
    const found =
        known.get(key) ??
        [...readFileSync(file, 'utf8').matchAll(kind)]
            .map((match) => fileOf(file, match[1]!))
            .filter((path) => path !== undefined);
    known.set(key, found);

    return found;
}

const filesIn = (file: string, kinds: RegExp[]) =>
    kinds.flatMap((kind) => filesOfKind(file, kind));

function reachedBy(page: string, kinds: RegExp[]): string[] {
    const seen = new Set<string>();
    const next = [join(root, page), join(root, 'kit/theme/kit-root.tsx')];

    while (next.length > 0) {
        const file = next.pop()!;

        if (!seen.has(file)) {
            seen.add(file);
            next.push(...filesIn(file, kinds));
        }
    }

    return [...seen].map(nameOf);
}

const CALL_PAGES = [
    'pages/admin/hw/call.tsx',
    'pages/console/calls/call.tsx',
    'pages/console/work/consult.tsx',
    'pages/patient/calls/call.tsx',
];
/** The player of a recording lies beside the call and is light: it may be anywhere, the call itself may not. */
const PLAYER = [
    'kit/call/recording-page.tsx',
    'kit/call/timeline.ts',
    'kit/call/two-films.tsx',
];
const pages = sources.filter((path) => path.startsWith('pages/'));
const others = pages.filter((path) => !CALL_PAGES.includes(path));

describe('the weight of a call', () => {
    it('is brought by one file', () => {
        expect(
            sources.filter((path) =>
                /from\s*['"]livekit-client/.test(
                    readFileSync(join(root, path), 'utf8'),
                ),
            ),
        ).toEqual(['kit/call/line.ts']);
    });

    it('is on no other page, not even later', () => {
        expect(others.length).toBeGreaterThan(80);
        expect(
            others.filter((page) =>
                reachedBy(page, [TOGETHER, LATER]).some(
                    (file) =>
                        file.startsWith('kit/call/') && !PLAYER.includes(file),
                ),
            ),
        ).toEqual([]);
    });

    it.each(CALL_PAGES)('%s stands before it is fetched', (page) => {
        const first = reachedBy(page, [TOGETHER]);

        expect(first).toContain('kit/call/room.ts');
        expect(first).not.toContain('kit/call/line.ts');
        expect(first).not.toContain('kit/call/live.tsx');
        expect(reachedBy(page, [TOGETHER, LATER])).toEqual(
            expect.arrayContaining(['kit/call/line.ts', 'kit/call/live.tsx']),
        );
    });
});
