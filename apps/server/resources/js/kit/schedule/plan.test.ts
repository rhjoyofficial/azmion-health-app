// The plan as data: which blocks are in force, what the server would refuse, and how times are written.
import { describe, expect, it } from 'vite-plus/test';
import { createTranslator } from '@/kit/i18n/i18n';
import { messagesFor } from '@/kit/test/render';
import { GP, planBlock } from '@/kit/test/schedule-fixtures';
import {
    addDays,
    blockProblem,
    blocksOn,
    clockText,
    consultsIn,
    laterStart,
    nextMark,
    planBody,
    samePlan,
    spanText,
} from './plan';
import type { BlockDraft } from './plan';

const t = createTranslator('en', messagesFor('en'), 'latin', 'lakh');

function draft(change: Partial<BlockDraft> = {}): BlockDraft {
    const { validFrom: _from, validTo: _to, ...block } = planBlock();

    return { ...block, ...change };
}

describe('the blocks of a day of the calendar', () => {
    const blocks = [
        planBlock({
            weekday: 1,
            validFrom: '2027-01-01',
            validTo: '2027-01-19',
        }),
        planBlock({ weekday: 5, validFrom: '2027-01-20' }),
        planBlock({ weekday: 6, validFrom: '2027-01-20' }),
        planBlock({ weekday: 7, validFrom: '2027-02-01' }),
    ];

    it('are those in force on it, first and last day included, Saturday first', () => {
        const days = (day: string) =>
            blocksOn(blocks, day).map((block) => block.weekday);

        expect(days('2027-01-19')).toEqual([1]);
        expect(days('2027-01-20')).toEqual([6, 5]);
        expect(days('2027-02-01')).toEqual([6, 7, 5]);
        expect(blocksOn(blocks, '2027-01-19')[0]).not.toHaveProperty(
            'validFrom',
        );
    });

    it('and the next day other hours begin', () => {
        expect(laterStart(blocks, '2027-01-19')).toBe('2027-01-20');
        expect(laterStart(blocks, '2027-01-20')).toBe('2027-02-01');
        expect(laterStart(blocks, '2027-02-01')).toBeNull();
    });
});

describe('what the server would refuse', () => {
    it.each([
        ['nothing', {}, null],
        ['an end before the start', { end: '09:00' }, 'end_before_start'],
        ['a part of a consult', { end: '10:10' }, 'whole_consults'],
        ['a minute between the marks', { start: '09:03' }, 'five_minutes'],
        ['an end between the marks', { end: '09:33' }, 'five_minutes'],
        ['no kind of consult', { modes: [] }, 'no_mode'],
        [
            'over another time',
            { start: '10:45', end: '12:00' },
            'blocks_overlap',
        ],
        ['next to another time', { start: '11:00', end: '12:00' }, null],
        ['the end of the day', { start: '23:00', end: '24:00' }, null],
    ] as const)('%s', (_name, change, key) => {
        const others = [
            draft({ start: '10:30', end: '11:00' }),
            draft({ weekday: 6 }),
        ];
        const problem = blockProblem(
            draft({ end: '10:30', ...change } as Partial<BlockDraft>),
            others,
        );

        expect(problem?.key ?? null).toBe(
            key === null ? null : `schedule.error.${key}`,
        );
    });
});

it('two plans are the same whatever the order, and no speciality is the main one', () => {
    const a = [draft(), draft({ weekday: 6, modes: ['audio', 'video'] })];
    const b = [draft({ weekday: 6 }), draft({ specialityId: GP.id })];

    expect(samePlan(a, b, [GP])).toBe(true);
    expect(samePlan(a, [draft()], [GP])).toBe(false);
    expect(samePlan([draft()], [draft({ slotMinutes: 20 })], [GP])).toBe(false);
});

it('the body has the names of the server', () => {
    expect(planBody('2027-01-15', [draft()])).toEqual({
        effective_from: '2027-01-15',
        blocks: [
            {
                weekday: 7,
                start: '09:00',
                end: '11:00',
                slot_minutes: 15,
                modes: ['video', 'audio'],
                speciality_id: null,
            },
        ],
    });
    expect(consultsIn(draft())).toBe(8);
});

it('times and days are written for people, in Dhaka', () => {
    expect(clockText('24:00', 'latin')).toBe('12:00 am');
    expect(clockText('12:30', 'latin')).toBe('12:30 pm');
    expect(clockText('09:05', 'bangla')).toBe('৯:০৫ am');
    expect(addDays('2027-02-28', 1)).toBe('2027-03-01');
    expect(nextMark(new Date('2027-01-15T17:57:10Z'))).toBe('2027-01-16 00:00');
    expect(nextMark(new Date('2027-01-15T06:00:00Z'))).toBe('2027-01-15 12:05');

    const span = (from: string, to: string) => spanText(t, 'latin', from, to);
    expect(span('2027-01-16T18:00:00Z', '2027-01-17T18:00:00Z')).toBe(
        '17/01/2027, all day',
    );
    expect(span('2027-01-16T18:00:00Z', '2027-01-19T18:00:00Z')).toBe(
        '17/01/2027 to 19/01/2027, all day',
    );
    expect(span('2027-01-17T15:00:00Z', '2027-01-17T18:00:00Z')).toBe(
        '17/01/2027, 9:00 pm to 12:00 am',
    );
    expect(span('2027-01-17T03:00:00Z', '2027-01-18T04:00:00Z')).toBe(
        '17/01/2027 9:00 am to 18/01/2027 10:00 am',
    );
});
