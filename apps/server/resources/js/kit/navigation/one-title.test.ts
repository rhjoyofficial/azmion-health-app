// A signed-in page has one h1, and its frame writes it: WorkTopBar, the bar of the lite layout, or the heads that stand alone below.
import { globSync, readFileSync } from 'node:fs';
import { expect, it } from 'vite-plus/test';

const ROOT = 'resources/js';
/** The frames that write the title, and the pages that stand without a frame. */
const WRITES_IT = [
    'kit/auth/code-step.tsx',
    'kit/feedback/error-page.tsx',
    'kit/layouts/lite-layout.tsx',
    'kit/theme/page-guard.tsx',
];

it('no signed-in page writes a title of its own beside that of its frame', () => {
    const wrong = globSync(
        ['kit/**/*.tsx', 'pages/{admin,console,patient}/**/*.tsx'],
        { cwd: ROOT },
    )
        .map((path) => path.replaceAll('\\', '/'))
        .filter((path) => !path.endsWith('.test.tsx'))
        .filter((path) =>
            readFileSync(`${ROOT}/${path}`, 'utf8').includes('<h1'),
        );

    expect(wrong.sort()).toEqual(WRITES_IT);
});
