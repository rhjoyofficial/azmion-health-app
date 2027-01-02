// Echo and Pusher weigh as much as a page. The notice centre, the page of support, the two pages of "a doctor now", the two pages of a
// call and the talk with the helper load them after they stand, and no other page of the app holds them.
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

it('stands in four files, and only "a doctor now", the home of a patient, the board, the day of a doctor, a call and the talk with the helper load the last three, once they stand', () => {
    expect(holding(/from '@\/lib\/echo'/).toSorted()).toEqual([
        'kit/call/live.tsx',
        'kit/helper/live.tsx',
        'kit/notices/live.tsx',
        'kit/queue/live.tsx',
    ]);

    for (const [line, pages] of [
        [
            'kit/queue/live',
            [
                // The home of a patient who waits (WP-26); the page loads this part only then.
                'kit/home/live.tsx',
                // The board of the shift (WP-19) hears when the line moves.
                'pages/console/duty/board.tsx',
                'pages/console/duty/index.tsx',
                // The day of a doctor (WP-19) shows the same call for a patient.
                'pages/console/home.tsx',
                'pages/patient/instant/wait.tsx',
            ],
        ],
        [
            'kit/call/live',
            // One part for the page of the call and the workspace of the doctor (WP-19).
            ['kit/call/doctor-part.tsx', 'pages/patient/calls/call.tsx'],
        ],
        ['kit/helper/live', ['pages/patient/helper/index.tsx']],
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
