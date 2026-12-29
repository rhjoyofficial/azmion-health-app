// The rule for the time to a page a phone can use (NFR-03): over 3,000 ms is red, but on GitHub, whose machines have no
// known speed, it is a warning. That is said by one variable of ci.yml, never guessed.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';
import { judgeReady, readyRule } from '../../../tests/site/ready-rule.mjs';

const both = (median: unknown) => ({
    '/bn': { loads: [900], median: 900 },
    '/bn/doctors': { loads: [median], median },
});
const outcome = (median: unknown, rule: string) => {
    const { failures, warnings } = judgeReady(both(median), rule);

    return { red: failures.length, warned: warnings.length };
};

describe('the ceiling of 3,000 ms', () => {
    it.each([
        [2_999, 'fail', { red: 0, warned: 0 }],
        [3_000, 'fail', { red: 0, warned: 0 }],
        [3_001, 'fail', { red: 1, warned: 0 }],
        [2_999, 'warn', { red: 0, warned: 0 }],
        [3_000, 'warn', { red: 0, warned: 0 }],
        [3_001, 'warn', { red: 0, warned: 1 }],
    ])('%i ms, rule "%s"', (median, rule, expected) => {
        expect(outcome(median, rule)).toEqual(expected);
    });

    it.each(['fail', 'warn'])('no number at all is red, rule "%s"', (rule) => {
        for (const nothing of [undefined, null, Number.NaN, 0, '2000']) {
            expect(outcome(nothing, rule)).toEqual({ red: 1, warned: 0 });
        }
        expect(judgeReady({}, rule).failures).toHaveLength(1);
    });

    it('says which rule was used, the page and its number', () => {
        for (const rule of ['fail', 'warn']) {
            const { said } = judgeReady(both(3_001), rule);

            expect(said).toContain(`SITE_READY_RULE=${rule}`);
            expect(said).toContain('/bn/doctors');
            expect(said).toContain('3001');
        }
    });
});

describe('the switch', () => {
    it('is the one variable; without it the ceiling is hard, GitHub or not', () => {
        expect(readyRule({})).toBe('fail');
        expect(readyRule({ SITE_READY_RULE: '' })).toBe('fail');
        expect(readyRule({ CI: 'true', GITHUB_ACTIONS: 'true' })).toBe('fail');
        expect(readyRule({ SITE_READY_RULE: 'fail' })).toBe('fail');
        expect(readyRule({ SITE_READY_RULE: 'warn' })).toBe('warn');
    });

    it('refuses a word it does not know', () => {
        expect(() => readyRule({ SITE_READY_RULE: 'off' })).toThrow(
            /SITE_READY_RULE/,
        );
    });

    it('is set to "warn" in ci.yml only; the starter of the PC sets "fail"', () => {
        const root = resolve('../..');
        const read = (path: string) =>
            readFileSync(resolve(root, path), 'utf8');

        expect(
            read('.github/workflows/ci.yml').match(
                /^ +SITE_READY_RULE: \S+$/gm,
            ),
        ).toEqual(['          SITE_READY_RULE: warn']);
        expect(read('scripts/site-journeys.ps1')).toContain(
            "$env:SITE_READY_RULE = 'fail'",
        );
        expect(read('scripts/ci-site-journeys.sh')).not.toContain(
            'SITE_READY_RULE',
        );
    });
});
