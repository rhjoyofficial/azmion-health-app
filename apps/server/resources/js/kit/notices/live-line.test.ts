// Echo and Pusher weigh as much as a page. The notice centre loads them after it stands, and no other page of the app holds them.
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

it('is loaded by the notice centre alone, and only when that stands', () => {
    expect(holding(/from '@\/lib\/echo'/)).toEqual(['kit/notices/live.tsx']);
    expect(holding(/['"](?:@\/kit\/notices|\.)\/live['"]/)).toEqual([
        'kit/notices/notice-centre.tsx',
    ]);
    expect(
        readFileSync(join(root, 'kit/notices/notice-centre.tsx'), 'utf8'),
    ).toMatch(/lazy\(\(\) => import\('\.\/live'\)\)/);
});
