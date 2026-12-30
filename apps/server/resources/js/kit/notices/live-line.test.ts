// Echo and Pusher weigh as much as a page. The notice centre and the two pages of "a doctor now" load them after they stand, and no other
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

it('stands in two files, and only the two pages of "a doctor now" load the second, once they stand', () => {
    expect(holding(/from '@\/lib\/echo'/).toSorted()).toEqual([
        'kit/notices/live.tsx',
        'kit/queue/live.tsx',
    ]);

    const pages = holding(/['"]@\/kit\/queue\/live['"]/).toSorted();

    expect(pages).toEqual([
        'pages/console/duty/index.tsx',
        'pages/patient/instant/wait.tsx',
    ]);

    for (const page of pages) {
        const source = readFileSync(join(root, page), 'utf8');

        expect(source).toMatch(/import\('@\/kit\/queue\/live'\)/);
        expect(source).not.toMatch(/from '@\/kit\/queue\/live'/);
    }
});

it('is loaded by the notice centre only when that stands', () => {
    expect(holding(/['"](?:@\/kit\/notices|\.)\/live['"]/)).toEqual([
        'kit/notices/notice-centre.tsx',
    ]);
    expect(
        readFileSync(join(root, 'kit/notices/notice-centre.tsx'), 'utf8'),
    ).toMatch(/lazy\(\(\) => import\('\.\/live'\)\)/);
});
