// Echo and Pusher weigh as much as a page. The notice centre and the page of support load them after they stand, and no other
// page of the app holds them.
import { readFileSync, readdirSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { expect, it } from 'vite-plus/test';

const root = resolve('resources/js');
const sources = readdirSync(root, { recursive: true, encoding: 'utf8' })
    .map((name) => name.replaceAll('\\', '/'))
    .filter((name) => /\.tsx?$/.test(name) && !name.includes('.test.'));
const holding = (pattern: RegExp) =>
    sources.filter((name) =>
        pattern.test(readFileSync(join(root, name), 'utf8')),
    );

it('is loaded by the notice centre and the page of support alone, and only when those stand', () => {
    expect(holding(/from '@\/lib\/echo'/)).toEqual(['kit/notices/live.tsx']);
    expect(holding(/['"](?:@\/kit\/notices|\.)\/live['"]/)).toEqual([
        'kit/notices/notice-centre.tsx',
        'kit/support/support-page.tsx',
    ]);
    for (const page of [
        'kit/notices/notice-centre.tsx',
        'kit/support/support-page.tsx',
    ]) {
        expect(readFileSync(join(root, page), 'utf8')).toMatch(
            /lazy\(\(\) => import\('(?:@\/kit\/notices|\.)\/live'\)\)/,
        );
    }
});
