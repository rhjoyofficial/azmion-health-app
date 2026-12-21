// The AD-38 preview scope (plan-WP-09 decision 27; WP-09 step 5, round 1 finding R1-13). The preview
// container carries the server's answered scales inline (--dorodi-primary-600 and the rest), but a
// theme token such as --surface-primary is resolved where it is declared, on :root, so the preview
// kept the old colours. A [data-brand-scope] block declares every Light theme token that reads a
// brand scale again, so it resolves against the scales on the container. This test keeps that block
// complete: every such :root declaration of tokens.css and app.css must be in it, word for word.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';

// Comments out first: a comment above a selector would read as part of it.
const css = ['resources/css/tokens.css', 'resources/css/app.css'].map((file) =>
    readFileSync(resolve(file), 'utf8').replace(/\/\*[\s\S]*?\*\//g, ''),
);

/** The bodies of every top-level block whose selector list is exactly `selector`. */
function blocks(source: string, selector: string): string[] {
    const found: string[] = [];
    const pattern = /(^|\n)([^{}\n][^{}]*?)\{([^{}]*)\}/g;
    for (const match of source.matchAll(pattern)) {
        if (match[2]!.trim() === selector) {
            found.push(match[3]!);
        }
    }

    return found;
}

/** `--token: var(--dorodi-<scale>-<step>)` declarations that read a brand scale. */
function scaleReads(body: string): string[] {
    return [
        ...body.matchAll(
            /(--[a-z0-9-]+):\s*var\(--dorodi-(?:primary|ai|perk|danger)-\d+\);/g,
        ),
    ].map((match) => match[0].replace(/\s+/g, ' '));
}

describe('brand preview scope tokens', () => {
    it('declares again every Light theme token that reads a brand scale', () => {
        const light = css.flatMap((source) =>
            blocks(source, ':root').flatMap(scaleReads),
        );
        const scope = css.flatMap((source) =>
            blocks(source, '[data-brand-scope]').flatMap(scaleReads),
        );

        expect(light.length).toBeGreaterThan(20);
        expect(scope.sort()).toEqual([...new Set(light)].sort());
    });
});
