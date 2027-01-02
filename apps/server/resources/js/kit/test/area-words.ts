// The test of a page gets the words its page gets, not every word file (kit/i18n/surfaces.ts), so a toast, a
// dialog or a menu that needs a word of another area shows its key in the test too. renderKit and
// renderKitPage use this; a word that was asked for and is not there fails the test that asked.
import { afterEach, expect } from 'vite-plus/test';
import { wordSurfaceOf } from '@/kit/i18n/surfaces';

/**
 * The page a test file stands for, by the folder of the file: `pages/console/shifts/swaps.test.tsx` is a page of
 * the console, and `pages/patient/home.picker.test.tsx` is the page `patient/home`. Any other test, also one at the root of `pages/` that goes through more than one area, has
 * every word.
 */
export function pageOfThisTest(): string {
    const file = expect.getState().testPath?.replaceAll('\\', '/') ?? '';

    return (
        /\/resources\/js\/pages\/((?:patient|console|admin)\/.+|error)\.test\.tsx?$/
            .exec(file)?.[1]
            ?.replace(/\..*$/, '') ?? 'test'
    );
}

export const areaOfThisTest = () => wordSurfaceOf(pageOfThisTest());

// t() says so in development (kit/i18n/i18n.tsx) and shows the key.
const SAID = /^Missing translation: (\S+)/;
// Three places ask for the word of a code of the server and have another text when nobody wrote one:
// pages/admin/history.tsx, kit/auth/code-step.tsx and pages/patient/auth/keep-account.tsx. Only a word that is in
// no file at all is meant: a word that is written and not loaded in this area is missing here too.
const HAS_OTHER_TEXT = /^(admin_common\.action|auth_errors|accounts_errors)\./;
const written = new Set(
    Object.values(
        import.meta.glob<Record<string, string>>(
            '../../../../lang/json/*/en.json',
            { eager: true, import: 'default' },
        ),
    ).flatMap((words) => Object.keys(words)),
);
const missing = new Set<string>();
const { error } = console;
console.error = (...values: unknown[]) => {
    const key = SAID.exec(String(values[0]))?.[1];

    if (key && (written.has(key) || !HAS_OTHER_TEXT.test(key))) {
        missing.add(key);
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
