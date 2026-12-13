// Kit components use design tokens only (plan-WP-06 tests): no hex, rgb( or oklch( literal in
// resources/js/kit outside tests. Brand colours arrive as CSS variables from the server.
import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';

const kitRoot = join(process.cwd(), 'resources/js/kit');

function sourceFiles(dir: string): string[] {
    return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const path = join(dir, entry.name);

        if (entry.isDirectory()) {
            return entry.name === 'test' ? [] : sourceFiles(path);
        }

        return /\.(ts|tsx)$/.test(entry.name) &&
            !/\.test\.tsx?$/.test(entry.name)
            ? [path]
            : [];
    });
}

describe('kit colours', () => {
    it('has no raw colour literal in any kit source file', () => {
        const offenders = sourceFiles(kitRoot).flatMap((file) =>
            readFileSync(file, 'utf8')
                .split('\n')
                .flatMap((line, index) =>
                    /#[0-9a-fA-F]{3,8}\b|\brgba?\(|\boklch\(|\bhsla?\(/.test(
                        line,
                    )
                        ? [
                              `${relative(kitRoot, file)}:${index + 1}: ${line.trim()}`,
                          ]
                        : [],
                ),
        );

        expect(offenders).toEqual([]);
    });
});
