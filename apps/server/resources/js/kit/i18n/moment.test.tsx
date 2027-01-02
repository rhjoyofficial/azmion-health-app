// A time alone is a time of today (finding 54): on every other day in Dhaka the day stands before it.
import { screen } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { DateText } from '@/kit/display/text';
import { renderKit } from '@/kit/test/render';
import { formatMoment } from './format';

const now = '2027-01-15T09:00:00Z';
beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date(now) });
});
afterEach(() => vi.useRealTimers());

describe('formatMoment', () => {
    it.each([
        ['later today', '2027-01-15T15:30:00Z', '9:30 pm'],
        ['the first minute of today', '2027-01-14T18:00:00Z', '12:00 am'],
        [
            'the last minute of yesterday',
            '2027-01-14T17:59:00Z',
            '14/01/2027 11:59 pm',
        ],
        [
            'the first minute of tomorrow',
            '2027-01-15T18:00:00Z',
            '16/01/2027 12:00 am',
        ],
        ['tomorrow morning', '2027-01-16T03:10:00Z', '16/01/2027 9:10 am'],
    ])('%s', (_when, moment, words) => {
        expect(formatMoment(moment)).toBe(words);
    });

    it('writes the digits that were asked for', () => {
        expect(formatMoment('2027-01-16T03:10:00Z', { digits: 'bangla' })).toBe(
            '১৬/০১/২০২৭ ৯:১০ am',
        );
    });
});

it('is a mode of DateText', () => {
    renderKit(<DateText value="2027-01-16T03:10:00Z" mode="moment" />);

    expect(screen.getByText('16/01/2027 9:10 am')).toHaveAttribute(
        'datetime',
        '2027-01-16T03:10:00Z',
    );
});
