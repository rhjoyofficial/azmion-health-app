// Echo and Pusher weigh as much as a page. The notice centre, the page of support, the two pages of "a doctor now" and the two pages of a
// call load them after they stand, and no other page of the app holds them.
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

it('stands in three files, and only the pages of "a doctor now" and of a call load the last two, once they stand', () => {
    expect(holding(/from '@\/lib\/echo'/).toSorted()).toEqual([
        'kit/call/live.tsx',
        'kit/notices/live.tsx',
        'kit/queue/live.tsx',
    ]);

    for (const [line, pages] of [
        [
            'kit/queue/live',
            ['pages/console/duty/index.tsx', 'pages/patient/instant/wait.tsx'],
        ],
        [
            'kit/call/live',
            ['pages/console/calls/call.tsx', 'pages/patient/calls/call.tsx'],
        ],
    ] as const) {
        expect(holding(new RegExp(`['"]@/${line}['"]`)).toSorted()).toEqual(
            pages,
        );

        for (const page of pages) {
            const source = readFileSync(join(root, page), 'utf8');

            expect(source).toContain(`import('@/${line}')`);
            expect(source).not.toContain(`from '@/${line}'`);
        }
    }
});

it('is loaded by the notice centre and the page of support alone, and only when those stand', () => {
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
