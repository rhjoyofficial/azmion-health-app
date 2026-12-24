// The test of a page gets the words its page gets, not every word file (kit/i18n/surfaces.ts), so a toast, a
// dialog or a menu that needs a word of another area shows its key in the test too. renderKit and
// renderKitPage use this; a word that was asked for and is not there fails the test that asked.
import { afterEach, expect } from 'vite-plus/test';
import { wordSurfaceOf } from '@/kit/i18n/surfaces';

/**
 * The page a test file stands for, by the folder of the file: `pages/console/shifts/swaps.test.tsx` is a page of
 * the console. Any other test, also one at the root of `pages/` that goes through more than one area, has
 * every word.
 */
export function pageOfThisTest(): string {
    const file = expect.getState().testPath?.replaceAll('\\', '/') ?? '';

    return (
        /\/resources\/js\/pages\/((?:patient|console|admin)\/.+|error)\.test\.tsx?$/.exec(
            file,
        )?.[1] ?? 'test'
    );
}

export const areaOfThisTest = () => wordSurfaceOf(pageOfThisTest());

// t() says so in development (kit/i18n/i18n.tsx) and shows the key.
const missing = new Set<string>();
const { error } = console;
console.error = (...values: unknown[]) => {
    if (String(values[0]).startsWith('Missing translation: ')) {
        missing.add(String(values[0]));
    }

    error(...values);
};

afterEach(() => {
    const words = [...missing];
    missing.clear();

    if (pageOfThisTest() !== 'test') {
        expect(words).toEqual([]);
    }
});
