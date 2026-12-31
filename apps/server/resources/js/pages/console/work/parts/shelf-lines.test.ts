// What a template brings into a draft (plan-WP-19 decision 10): beside what stands there, and never twice.
import { describe, expect, it } from 'vite-plus/test';
import { inputOf } from '@/kit/rx/use-rx-draft';
import { paracetamol, written } from '@/pages/console/consults/samples';
import type { WorkTakenTemplate } from '@/types/work-pages';
import { shelf } from '@/kit/test/work-samples';
import { lineOf, marksOf, withTemplate } from './shelf-lines';

const taken: WorkTakenTemplate = {
    kind: 'prescription',
    lines: [
        { ...paracetamol, key: 'a' },
        { ...paracetamol, key: 'b', continuesKey: 'a' },
    ],
    gone: [],
    adviceBn: 'পানি পান করুন',
    adviceEn: null,
    followUpAfterDays: 7,
    tests: [{ name: 'cbc', note: null }],
    note: null,
};
const keys = () => {
    let n = 0;

    return () => `k${(n += 1)}`;
};
const input = {
    ...inputOf(written),
    adviceBn: '',
    followUpAfterDays: 3,
    tests: [{ name: 'CBC', note: null }],
};

describe('a template in the draft', () => {
    it('gives the lines keys of their own and leaves everything that stands there', () => {
        const next = withTemplate(input, taken, keys())!;

        expect(next.lines.slice(0, input.lines.length)).toEqual(input.lines);
        expect(
            next.lines
                .slice(-2)
                .map(({ key, continuesKey }) => [key, continuesKey]),
        ).toEqual([
            ['k1', null],
            ['k2', 'k1'],
        ]);
        expect(next.followUpAfterDays).toBe(3);
        expect(next.tests).toEqual(input.tests);
        expect(next.adviceBn).toBe('পানি পান করুন');
        expect(next.diagnosis).toBe(input.diagnosis);
    });

    it('says no when there is no room', () => {
        const many = Array.from({ length: 30 }, () => paracetamol);

        expect(
            withTemplate({ ...input, lines: many }, taken, keys()),
        ).toBeNull();
    });

    it('writes the advice once, also when it is taken twice', () => {
        const once = withTemplate(input, taken, keys())!;

        expect(withTemplate(once, taken, keys())!.adviceBn).toBe(once.adviceBn);
    });
});

describe('a favourite', () => {
    it('brings the usual dose, and none when its medicine has left the list', () => {
        expect(lineOf(shelf.favourites[0]!, 'k')).toMatchObject({
            medicineId: 'm1',
            morning: '1',
            noon: '0',
            night: '1',
            unit: 'tablet',
            route: 'oral',
            days: 5,
            ownWordsAgree: false,
        });
        expect(lineOf(shelf.favourites[1]!, 'k')).toBeNull();
    });

    it.each([
        [{ kind: 'marks', morning: '1', noon: null, night: '0.5' }, '1-0-0.5'],
        [{ kind: 'marks', morning: '0.3', noon: null, night: null }, null],
        [{ kind: 'weekly', morning: '1', noon: null, night: null }, null],
    ] as const)('keeps %o as %s', (dose, marks) => {
        expect(marksOf({ ...paracetamol, ...dose })).toBe(marks);
    });
});
